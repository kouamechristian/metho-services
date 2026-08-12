import 'package:flutter/foundation.dart';
import 'package:flutter_local_notifications/flutter_local_notifications.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'package:metho_services_mobile/noyau/modeles/commande.dart';

/// Avertit l'utilisateur d'un changement d'état.
///
/// ═════════════════════════════════════════════════════════════════════════
///  CE QUE CE SERVICE FAIT — ET CE QU'IL NE PEUT PAS FAIRE
///
///  Il affiche des notifications **locales** : émises par l'application
///  elle-même, quand elle constate qu'une commande a changé d'étape. Elles
///  ressemblent en tout point à des notifications push et sont utiles —
///  l'utilisateur n'a pas besoin de garder l'écran de suivi ouvert.
///
///  Mais elles ne fonctionnent que **tant que l'application tourne**. Une
///  notification reçue application fermée exige trois choses qui n'existent
///  pas encore :
///
///   1. un projet Firebase et son `google-services.json` ;
///   2. un endpoint serveur qui enregistre le jeton d'appareil de chaque
///      compte — rien de tel dans l'API à ce jour ;
///   3. l'envoi côté serveur à chaque transition de workflow.
///
///  Les trois relèvent de la phase notifications, qui n'a pas eu lieu. Ce
///  service est écrit pour qu'elle se greffe dessus sans rien réécrire :
///  quand FCM arrivera, il suffira d'appeler [afficher] depuis le gestionnaire
///  de message, et le rendu sera déjà le bon.
/// ═════════════════════════════════════════════════════════════════════════
class ServiceNotifications {
  ServiceNotifications(this._greffon);

  final FlutterLocalNotificationsPlugin _greffon;

  /// Canal Android. Le déclarer permet à l'utilisateur de couper ces
  /// notifications sans couper toute l'application — et à Android de leur
  /// donner un son et une priorité cohérents.
  static const _canal = AndroidNotificationChannel(
    'suivi_commandes',
    'Suivi des commandes',
    description: 'Avancement de vos commandes, devis et réservations.',
    importance: Importance.high,
  );

  bool _pret = false;

  /// À appeler une fois au démarrage.
  ///
  /// N'exige rien de l'utilisateur : la permission n'est demandée qu'au
  /// moment où l'on a réellement quelque chose à annoncer (voir
  /// [demanderLAutorisation]). Réclamer un droit avant d'en avoir l'usage,
  /// c'est se le faire refuser.
  Future<void> preparer() async {
    if (_pret) return;

    await _greffon.initialize(
      settings: const InitializationSettings(
        android: AndroidInitializationSettings('@mipmap/ic_launcher'),
      ),
    );

    await _greffon
        .resolvePlatformSpecificImplementation<
            AndroidFlutterLocalNotificationsPlugin>()
        ?.createNotificationChannel(_canal);

    _pret = true;
  }

  /// Demande l'autorisation d'afficher des notifications (Android 13+).
  ///
  /// Rend `false` si elle est refusée : l'appelant ne doit pas insister, mais
  /// il n'a pas non plus à traiter cela comme une panne. Le suivi à l'écran
  /// continue de fonctionner.
  Future<bool> demanderLAutorisation() async {
    await preparer();

    final android = _greffon.resolvePlatformSpecificImplementation<
        AndroidFlutterLocalNotificationsPlugin>();

    return await android?.requestNotificationsPermission() ?? false;
  }

  /// Affiche une notification.
  ///
  /// [identifiant] sert à **remplacer** une notification déjà affichée pour
  /// le même dossier plutôt qu'à en empiler une nouvelle : un client qui suit
  /// une commande ne veut pas six lignes dans son volet, il veut la dernière.
  Future<void> afficher({
    required int identifiant,
    required String titre,
    required String corps,
    String? charge,
  }) async {
    await preparer();

    await _greffon.show(
      id: identifiant,
      title: titre,
      body: corps,
      payload: charge,
      notificationDetails: NotificationDetails(
        android: AndroidNotificationDetails(
          _canal.id,
          _canal.name,
          channelDescription: _canal.description,
          importance: Importance.high,
          priority: Priority.high,
          // Le texte d'une étape tient en une ligne, mais l'explication qui
          // l'accompagne non : le style étendu évite qu'elle soit tronquée.
          styleInformation: BigTextStyleInformation(corps),
        ),
      ),
    );
  }

  /// Annonce le passage d'une commande à une nouvelle étape.
  Future<void> annoncerLEtape({
    required int commandeId,
    required EtapeCommande etape,
  }) {
    return afficher(
      // Un identifiant par commande : la notification suivante remplace la
      // précédente au lieu de s'y ajouter.
      identifiant: _identifiantPour(commandeId),
      titre: 'Commande n°$commandeId — ${etape.libelle}',
      corps: etape.explication,
      charge: 'commande:$commandeId',
    );
  }

  /// Identifiant stable et borné.
  ///
  /// Android exige un entier 32 bits ; un identifiant de commande qui
  /// grandirait indéfiniment finirait par déborder. Le décalage évite la
  /// collision avec d'éventuels identifiants fixes.
  static int _identifiantPour(int commandeId) => 1000 + (commandeId % 100000);
}

final serviceNotificationsProvider = Provider<ServiceNotifications>((ref) {
  return ServiceNotifications(FlutterLocalNotificationsPlugin());
});

/// Mémoire des étapes déjà annoncées.
///
/// ─────────────────────────────────────────────────────────────────────────
///  POURQUOI IL FAUT SE SOUVENIR
///
///  Le suivi réinterroge le serveur toutes les vingt secondes et rend la même
///  étape à chaque fois. Sans mémoire, l'utilisateur recevrait une
///  notification identique trois fois par minute — le plus sûr moyen de le
///  faire couper les notifications de l'application pour de bon.
///
///  La mémoire vit en RAM et disparaît avec l'application. C'est assez : au
///  prochain lancement, la première lecture d'une commande fait foi et rien
///  n'est annoncé pour une étape déjà en place (voir `signaler`).
/// ─────────────────────────────────────────────────────────────────────────
class MemoireDesEtapes {
  final Map<int, EtapeCommande> _connues = {};

  /// Enregistre l'étape d'une commande et dit s'il faut l'annoncer.
  ///
  /// Rend `false` la première fois qu'une commande est vue : à l'ouverture
  /// d'un écran, l'étape courante n'est pas une nouvelle. Annoncer « votre
  /// commande est en livraison » au moment où l'utilisateur ouvre justement
  /// l'écran qui le lui montre n'apprend rien.
  bool signaler(int commandeId, EtapeCommande etape) {
    final connue = _connues[commandeId];
    _connues[commandeId] = etape;

    if (connue == null) return false;

    return connue != etape;
  }

  @visibleForTesting
  void oublier() => _connues.clear();
}

final memoireDesEtapesProvider = Provider<MemoireDesEtapes>(
  (ref) => MemoireDesEtapes(),
);
