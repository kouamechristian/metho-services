import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import 'package:metho_services_mobile/client/ecrans/accueil.dart';
import 'package:metho_services_mobile/client/ecrans/completer_profil_google.dart';
import 'package:metho_services_mobile/client/ecrans/inscription.dart';
import 'package:metho_services_mobile/client/ecrans/location/reservation.dart';
import 'package:metho_services_mobile/client/ecrans/marche/commande.dart';
import 'package:metho_services_mobile/client/ecrans/marche/historique.dart';
import 'package:metho_services_mobile/client/ecrans/marche/suivi_commande.dart';
import 'package:metho_services_mobile/client/ecrans/mes_dossiers.dart';
import 'package:metho_services_mobile/client/ecrans/paiement/paiement.dart';
import 'package:metho_services_mobile/client/ecrans/prestation/demande_prestation.dart';
import 'package:metho_services_mobile/noyau/auth/connexion_google.dart';
import 'package:metho_services_mobile/noyau/modeles/profil.dart';
import 'package:metho_services_mobile/noyau/navigation/espace.dart';
import 'package:metho_services_mobile/noyau/navigation/routeur_commun.dart';
import 'package:metho_services_mobile/noyau/theme/couleurs.dart';
import 'package:metho_services_mobile/noyau/theme/profondeur.dart';

/// Les chemins de l'application cliente.
///
/// Aucune route de mission n'y figure, et ce n'est pas un oubli : les écrans
/// du collecteur ne sont pas compilés dans ce binaire. Un client ne peut donc
/// pas les atteindre, même en forgeant l'URL à la main sur la version web.
class Chemins {
  const Chemins._();

  /// Accueil : les trois pôles.
  static const accueil = '/accueil';
  static const inscription = '/inscription';

  /// Achèvement d'une inscription par Google. Reçoit son
  /// `InscriptionGoogleEnAttente` par `extra`.
  static const completionGoogle = '/inscription/google';

  static const mesDossiers = '/mes-dossiers';

  /// Les trois parcours de demande.
  static const commandeMarche = '/demandes/commande';
  static const demandePrestation = '/demandes/prestation';
  static const reservation = '/demandes/reservation';

  /// Suivi d'une commande. L'identifiant se colle au chemin : `/commandes/42`.
  static const suiviCommande = '/commandes';
  static const historiqueCommandes = '/commandes/historique';

  /// Paiement d'un dossier. Reçoit sa `DemandeDePaiement` par `extra`.
  static const paiement = '/paiement';
}

/// L'espace client, tel que le routeur commun a besoin de le connaître.
const espaceClient = EspaceApplication(
  titre: 'Metho Services',
  intitule: 'Espace Client',
  accueil: Chemins.accueil,
  inscription: Chemins.inscription,
  completionGoogle: Chemins.completionGoogle,
  accepte: _accepteLeClient,
  accroche: 'Bon retour\nparmi nous',
  degrade: Degrades.primaire,
  lueur: Couleurs.primaryFixed,
  accent: Couleurs.primary,
  refus: 'Ce compte est un compte collaborateur. Pour consulter vos missions, '
      'utilisez l\'application Metho Collecteur.',
);

/// Un compte porteur du périmètre `client`.
///
/// Fonction nommée et non fermeture : [espaceClient] est `const`, et une
/// fermeture anonyme ne l'est pas.
bool _accepteLeClient(Profil profil) => profil.estClient;

final routeurProvider = Provider<GoRouter>((ref) {
  return construireLeRouteur(
    ref: ref,
    espace: espaceClient,
    routes: [
      GoRoute(path: Chemins.accueil, builder: (_, _) => const EcranAccueil()),
      GoRoute(
        path: Chemins.inscription,
        builder: (_, _) => const EcranInscription(),
      ),
      GoRoute(
        path: Chemins.completionGoogle,
        // Sans `extra`, il n'y a rien à compléter : on renvoie à
        // l'inscription ordinaire plutôt que d'afficher un écran vide. Le cas
        // se produit sur la version web, où l'URL peut être saisie à la main
        // ou rechargée — `extra` ne survit pas à un rechargement.
        redirect: (_, etat) =>
            etat.extra is InscriptionGoogleEnAttente ? null : Chemins.inscription,
        builder: (_, etat) => EcranCompleterProfilGoogle(
          enAttente: etat.extra! as InscriptionGoogleEnAttente,
        ),
      ),
      GoRoute(
        path: Chemins.mesDossiers,
        builder: (_, _) => const EcranMesDossiers(),
      ),
      GoRoute(
        path: Chemins.commandeMarche,
        builder: (_, _) => const EcranCommandeMarche(),
      ),
      GoRoute(
        path: Chemins.demandePrestation,
        builder: (_, _) => const EcranDemandePrestation(),
      ),
      GoRoute(
        path: Chemins.reservation,
        builder: (_, _) => const EcranReservation(),
      ),
      // Déclarée avant `/commandes/:id`, sinon « historique » serait lu
      // comme un identifiant et la route ne correspondrait jamais.
      GoRoute(
        path: Chemins.historiqueCommandes,
        builder: (_, _) => const EcranHistoriqueCommandes(),
      ),
      GoRoute(
        path: '${Chemins.suiviCommande}/:id',
        builder: (_, etat) => EcranSuiviCommande(
          id: int.tryParse(etat.pathParameters['id'] ?? '') ?? 0,
        ),
      ),
      GoRoute(
        path: Chemins.paiement,
        builder: (_, etat) {
          final demande = etat.extra;

          // Un paiement sans dossier n'a pas de sens : plutôt que d'ouvrir un
          // écran vide, on renvoie vers les dossiers.
          if (demande is! DemandeDePaiement) return const EcranMesDossiers();

          return EcranPaiement(demande: demande);
        },
      ),
    ],
  );
});
