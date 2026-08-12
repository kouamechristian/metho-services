import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'package:metho_services_mobile/noyau/api/client_api.dart';
import 'package:metho_services_mobile/noyau/modeles/commande.dart';

/// Les commandes Marché : détail et historique.
class DepotCommandes {
  const DepotCommandes(this._passerelle);

  final Passerelle _passerelle;

  /// `GET /api/marche/commandes/{id}` — détail, bilan financier compris.
  Future<CommandeDetail> commande(int id) async {
    final reponse = await _passerelle.obtenir('/api/marche/commandes/$id');

    return CommandeDetail.depuisJson(reponse['commande'] as Map<String, dynamic>);
  }

  /// `GET /api/marche/commandes` — toutes les commandes du compte.
  Future<List<CommandeDetail>> historique() async {
    final reponse = await _passerelle.obtenir('/api/marche/commandes');
    final brut = reponse['commandes'];

    if (brut is! List) return const [];

    final commandes = brut
        .whereType<Map<String, dynamic>>()
        .map(CommandeDetail.depuisJson)
        .toList();

    // La plus récente d'abord : c'est celle qu'on vient consulter.
    commandes.sort((a, b) {
      final gauche = a.dateCommande;
      final droite = b.dateCommande;

      if (gauche == null || droite == null) return b.id.compareTo(a.id);

      return droite.compareTo(gauche);
    });

    return commandes;
  }
}

final depotCommandesProvider = Provider<DepotCommandes>(
  (ref) => DepotCommandes(ref.watch(passerelleProvider)),
);

final historiqueCommandesProvider = FutureProvider<List<CommandeDetail>>(
  (ref) => ref.watch(depotCommandesProvider).historique(),
);

/// Suivi d'une commande, rafraîchi tant qu'elle avance.
///
/// ─────────────────────────────────────────────────────────────────────────
///  POURQUOI DU SONDAGE, ET NON DU TEMPS RÉEL
///
///  Un vrai temps réel demanderait que le serveur pousse — WebSocket, SSE,
///  ou Mercure. Rien de tel n'existe côté API aujourd'hui, et l'ajouter est
///  un chantier serveur, pas mobile.
///
///  Le sondage donne le même résultat perçu pour ce cas d'usage : une
///  commande change d'état quelques fois en une demi-journée, pas plusieurs
///  fois par seconde. Un rafraîchissement toutes les vingt secondes suffit
///  largement à ce que l'utilisateur voie l'étape changer sous ses yeux.
///
///  Deux garde-fous évitent qu'il coûte cher :
///
///  • il **s'arrête** dès que la commande atteint un état final — une
///    commande livrée ne bougera plus, l'interroger indéfiniment userait la
///    batterie pour rien ;
///  • `autoDispose` le coupe dès que l'écran se ferme : personne ne sonde en
///    arrière-plan.
/// ─────────────────────────────────────────────────────────────────────────
final suiviCommandeProvider =
    StreamProvider.autoDispose.family<CommandeDetail, int>((ref, id) async* {
  final depot = ref.watch(depotCommandesProvider);

  // `ref.mounted` n'existe pas sur le Ref d'un StreamProvider : on tient le
  // drapeau nous-mêmes. Sans lui, le sondage continuerait après la fermeture
  // de l'écran — et interrogerait le serveur pour un écran que plus personne
  // ne regarde.
  var actif = true;
  ref.onDispose(() => actif = false);

  var commande = await depot.commande(id);
  yield commande;

  while (!commande.etape.estFinale) {
    await Future<void>.delayed(intervalleDeSuivi);

    // L'écran a pu se fermer pendant l'attente.
    if (!actif) return;

    try {
      commande = await depot.commande(id);
      yield commande;
    } catch (_) {
      // Une coupure passagère ne doit pas faire tomber le suivi : on garde la
      // dernière étape connue et on réessaiera au tour suivant. Afficher une
      // erreur ici effacerait un écran qui reste parfaitement lisible.
      continue;
    }
  }
});

/// Intervalle entre deux interrogations.
///
/// Vingt secondes : assez court pour que le changement paraisse immédiat,
/// assez long pour qu'une demi-journée de suivi tienne en moins de deux cents
/// requêtes.
const Duration intervalleDeSuivi = Duration(seconds: 20);
