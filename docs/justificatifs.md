# Justificatifs de dépense (photos de reçus)

Chaque `DepenseMarche` peut porter la photo du reçu correspondant. Ces pièces sont comptables :
elles sont conservées hors de la racine web et ne sont servies qu'aux personnes habilitées.

| Élément | Emplacement |
|---|---|
| Stockage | [`src/Service/StockageJustificatifs.php`](../src/Service/StockageJustificatifs.php) |
| Consultation | [`src/Controller/Admin/JustificatifController.php`](../src/Controller/Admin/JustificatifController.php) |
| Nettoyage des orphelins | [`src/EventSubscriber/JustificatifCleanupSubscriber.php`](../src/EventSubscriber/JustificatifCleanupSubscriber.php) |
| Répertoire par défaut | `var/uploads/justificatifs/` — **hors de `public/`** |

---

## 1. Où sont les fichiers

Le répertoire est réglé par le paramètre `app.justificatifs_dir`, surchargeable par la variable
d'environnement `JUSTIFICATIFS_DIR` :

```dotenv
# En production, viser un emplacement extérieur au répertoire de déploiement,
# pour que les pièces survivent aux mises en ligne.
JUSTIFICATIFS_DIR=/var/lib/metho-services/justificatifs
```

La racine web est `public/`, qui ne contient que `index.php`. Le serveur ne peut donc pas livrer
un justificatif de lui-même : vérifié en interrogeant directement
`/var/uploads/justificatifs/…`, qui répond **404** là où `/index.php` répond 200.

Le répertoire doit être **inscriptible** par le compte du serveur web, et **inclus dans les
sauvegardes** : ces fichiers ne sont pas régénérables.

---

## 2. Écriture

Trois précautions à l'enregistrement :

- **Le nom d'origine n'est jamais réutilisé.** Un nom aléatoire de 32 caractères hexadécimaux est
  tiré, ce qui écarte d'un coup la traversée de répertoire, les extensions trompeuses et les
  collisions.
- **L'extension découle du type MIME détecté**, jamais de celle annoncée par le navigateur.
- **Le type est reconfronté à la liste blanche** dans le service, même si le formulaire l'a déjà
  validé.

Les fichiers sont rangés par mois (`2026/08/…`) pour éviter un répertoire unique de plusieurs
milliers d'entrées.

### Formats et taille

| | |
|---|---|
| Types acceptés | `image/jpeg`, `image/png`, `image/webp` |
| Taille maximale | 8 Mo (`StockageJustificatifs::TAILLE_MAX`) |

**SVG est volontairement exclu** : le format peut porter du script, et un justificatif est
toujours une photographie.

La contrainte de validation est définie une seule fois, dans `StockageJustificatifs::contrainte()`,
et partagée par les deux formulaires — les règles ne peuvent pas diverger entre l'écran de saisie
et celui d'ajout différé.

Refus constatés : un fichier texte renommé en `.jpg` → « Le justificatif doit être une image JPEG,
PNG ou WebP. » ; une image de 9 Mo → « Le justificatif ne doit pas dépasser 8 MB. »

> `Assert\Image` a besoin de **`symfony/mime`** pour déterminer le type réel. Sans ce paquet, la
> validation lève une `LogicException`. Il a été ajouté aux dépendances.

---

## 3. Lecture

`GET /admin/marche/justificatifs/{id}` — `{id}` étant celui de la **dépense**, non du fichier.

| Qui | Réponse |
|---|---|
| Superviseur, comptable, agent collecteur | 200, image |
| Chauffeur *(pas de `MARCHE_VIEW`)* | 403 |
| Visiteur anonyme | 302 vers la connexion |

L'habilitation retenue est `MARCHE_VIEW`, la même que celle qui ouvre la fiche de suivi : voir la
pièce et voir la commande vont de pair.

### Et le client, lui ?

`GET /espace-client/justificatifs/{id}` sert la même pièce au **client dont c'est l'argent**.

| Qui | Réponse |
|---|---|
| Le client titulaire de la commande | 200, image |
| Un autre client | 404 — comme un dossier étranger, jamais 403 |
| Visiteur anonyme | 302 vers la connexion |

Le budget confié reste l'argent du client : il est dépensé sur justificatifs, et le reliquat lui est
rendu à la livraison (voir [finance-marche.md](finance-marche.md)). Lui refuser la vue des reçus
reviendrait à lui demander de croire sur parole le décompte de ce qu'on a pris dans sa poche.

Le cloisonnement est celui de tout l'espace client : le client est résolu depuis le **compte
connecté**, jamais depuis l'identifiant d'URL, et un identifiant deviné n'ouvre rien. Deux routes
pour un même fichier — comme pour les devis et les factures — plutôt qu'une route à deux règles :
chacune porte la sienne, et une seule.

La pièce reste hors de `public/` et garde les mêmes précautions de lecture, décrites ci-dessous.

Le contrôleur applique trois précautions :

- le chemin lu en base est revalidé — un `realpath` hors du répertoire de stockage donne 404,
  y compris via `../../../.env` ou `2026/08/../../../.env` ;
- le `Content-Type` est **redéterminé à la lecture** à partir du contenu réel, jamais déduit d'une
  donnée stockée ;
- `X-Content-Type-Options: nosniff` et une réponse `private` sans cache, pour qu'aucun
  intermédiaire ne conserve une pièce comptable.

---

## 4. Cycle de vie

| Événement | Effet sur le fichier |
|---|---|
| Dépense créée avec un reçu | fichier écrit |
| Reçu joint après coup | fichier écrit |
| Reçu remplacé | nouveau fichier écrit, **ancien supprimé** |
| Dépense supprimée | fichier supprimé |
| Commande supprimée | dépenses en cascade, **fichiers supprimés** |

Le nettoyage est branché sur Doctrine (`postRemove` puis `postFlush`) et non sur le contrôleur :
les suppressions en cascade sont ainsi couvertes. L'effacement n'a lieu qu'après validation de la
transaction — un flush en échec ne doit pas laisser des fichiers détruits face à des lignes
toujours présentes.

Lors d'un remplacement, l'ancien fichier n'est supprimé qu'**après** l'enregistrement du nouveau
chemin : si l'écriture échouait, la dépense conserverait son reçu d'origine.

Toutes ces opérations passent par le journal d'audit, `DepenseMarche` étant `#[Auditable]` — le
remplacement d'un reçu y figure avec l'ancien et le nouveau chemin, et son auteur.

---

## 5. Limites connues

- **Un `DELETE` en SQL direct laisse les fichiers orphelins**, comme il échappe à la
  journalisation. Les suppressions doivent passer par l'`EntityManager`.
- **Pas de téléversement asynchrone ni de redimensionnement.** Une photo de 8 Mo est stockée
  telle quelle et rechargée en entier pour la vignette de la fiche de suivi. Si le volume devient
  gênant, générer une miniature à l'enregistrement.
- **Pas d'antivirus.** Les fichiers ne sont jamais exécutés et ne sont servis qu'en image avec
  `nosniff`, mais ils ne sont pas analysés pour autant.
- **`X-Sendfile` / `X-Accel-Redirect` ne sont pas activés** : PHP lit et renvoie le fichier
  lui-même. Sous forte charge, déléguer l'envoi au serveur web serait préférable.
