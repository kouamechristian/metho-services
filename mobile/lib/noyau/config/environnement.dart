/// Paramètres qui changent d'un poste à l'autre.
///
/// ─────────────────────────────────────────────────────────────────────────
///  POURQUOI `--dart-define` ET NON UN FICHIER
///
///  Un fichier de configuration lu à l'exécution finirait par être commité
///  avec l'adresse d'un poste précis, et le suivant passerait une heure à
///  comprendre pourquoi l'application ne joint rien. `--dart-define` est
///  compilé dans le binaire : chaque développeur passe la sienne, et rien ne
///  traîne dans le dépôt.
/// ─────────────────────────────────────────────────────────────────────────
class Environnement {
  const Environnement._();

  /// Racine de l'API.
  ///
  /// Le défaut vise le **serveur de production**, et c'est délibéré : un APK
  /// compilé sans `--dart-define` est un APK qu'on distribue par erreur avec
  /// l'adresse d'un poste de développement, et qui ne joint rien chez
  /// l'utilisateur. Le défaut le plus sûr est donc celui qui fonctionne pour
  /// tout le monde ; c'est au développeur de passer la sienne.
  ///
  /// Sur le poste de développement, ne pas utiliser `localhost` : depuis un
  /// téléphone branché en USB, il désigne le téléphone lui-même. C'est
  /// l'erreur qui coûte le plus de temps quand on débute sur appareil
  /// physique.
  ///
  ///     flutter run --dart-define=API_BASE_URL=http://192.168.1.42/metho-services/public
  ///
  /// Pour la version web servie par Symfony, la valeur est **relative** (en
  /// production, la chaîne vide : l'application est servie sous la racine du
  /// domaine). La page et l'API partagent alors la même origine, et le
  /// navigateur n'a aucun contrôle CORS à faire. Voir `deployer_web.ps1`.
  ///
  /// L'absence de `/` final est une convention tenue par tout le code : les
  /// chemins passés à [Passerelle] commencent tous par `/`.
  static const String urlApi = String.fromEnvironment(
    'API_BASE_URL',
    defaultValue: 'http://metho-services.31.207.39.182.nip.io',
  );

  /// Identifiant client **serveur** du projet Google, pour la connexion par
  /// compte Google.
  ///
  /// ───────────────────────────────────────────────────────────────────────
  ///  POURQUOI L'IDENTIFIANT « WEB » ET NON CELUI D'ANDROID
  ///
  ///  Le SDK Google produit un jeton d'identité destiné (`aud`) à
  ///  l'identifiant qu'on lui désigne par `serverClientId`. En lui passant
  ///  l'identifiant **web** — celui que le serveur Symfony connaît sous
  ///  `GOOGLE_OAUTH_CLIENT_ID` —, le jeton est émis pour lui, et le serveur
  ///  l'accepte sans configuration supplémentaire.
  ///
  ///  L'identifiant Android existe et reste nécessaire côté console Google
  ///  (c'est lui qui porte l'empreinte SHA-1 de la signature), mais il n'a pas
  ///  à figurer ici : ce n'est pas lui qu'on nomme comme destinataire.
  ///
  ///  iOS fait exception — son SDK émet pour l'identifiant iOS. C'est à quoi
  ///  sert `GOOGLE_OAUTH_AUDIENCES` côté serveur. Voir docs/connexion-google.md.
  /// ───────────────────────────────────────────────────────────────────────
  ///
  ///     flutter run --dart-define=GOOGLE_SERVER_CLIENT_ID=123-xxx.apps.googleusercontent.com
  ///
  /// Vide — le défaut — désactive la fonctionnalité : le bouton ne s'affiche
  /// pas, exactement comme le site web sans identifiants. Une application de
  /// développement se lance donc sans ouvrir de projet Google.
  static const String identifiantClientGoogle = String.fromEnvironment(
    'GOOGLE_SERVER_CLIENT_ID',
  );

  /// La connexion par Google est-elle utilisable sur cette compilation ?
  static bool get googleEstConfigure => identifiantClientGoogle.isNotEmpty;

  /// Délais réseau.
  ///
  /// Larges à dessein : une connexion mobile ivoirienne en bord de réseau met
  /// facilement plusieurs secondes à établir la liaison. Couper à 3 s
  /// afficherait une erreur là où il n'y a qu'une attente.
  static const Duration delaiConnexion = Duration(seconds: 15);
  static const Duration delaiReception = Duration(seconds: 30);

  /// Vrai quand l'API est jointe en clair (HTTP).
  ///
  /// C'est aujourd'hui le cas en production : le serveur ne porte pas encore
  /// de certificat, et Android l'accepte par une exception nominative
  /// (`res/xml/network_security_config.xml`). Sert ici à afficher un
  /// avertissement visible plutôt qu'à laisser croire que c'est normal — il
  /// disparaîtra de lui-même le jour où l'adresse passera en `https://`.
  static bool get estEnClair => urlApi.startsWith('http://');
}
