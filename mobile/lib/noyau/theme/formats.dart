import 'package:intl/intl.dart';

/// Mises en forme partagées.
///
/// Centralisées parce qu'un montant écrit « 25000 » sur un écran et
/// « 25 000 F » sur le suivant donne l'impression de deux applications
/// différentes — et, sur des sommes, d'une erreur.
class Formats {
  const Formats._();

  static final _nombre = NumberFormat.decimalPattern('fr');
  static final _jour = DateFormat('EEEE d MMMM yyyy', 'fr');
  static final _jourCourt = DateFormat('d MMM yyyy', 'fr');
  static final _jourEtHeure = DateFormat('d MMM yyyy à HH:mm', 'fr');

  /// Le franc CFA n'a pas de centimes : afficher des décimales laisserait
  /// croire à une précision qui n'existe pas.
  static String montant(int? francs) =>
      francs == null ? '—' : '${_nombre.format(francs)} F';

  static String date(DateTime? quand) =>
      quand == null ? '—' : _jour.format(quand);

  static String dateCourte(DateTime? quand) =>
      quand == null ? '—' : _jourCourt.format(quand);

  static String dateEtHeure(DateTime? quand) =>
      quand == null ? '—' : _jourEtHeure.format(quand);

  /// Durée lisible, à partir de secondes.
  ///
  /// L'API compte les prestations en secondes ; personne ne raisonne ainsi.
  static String duree(int? secondes) {
    if (secondes == null || secondes <= 0) return '—';

    final heures = secondes ~/ 3600;
    final minutes = (secondes % 3600) ~/ 60;

    if (heures == 0) return '$minutes min';
    if (minutes == 0) return '$heures h';

    return '$heures h $minutes';
  }

  /// « 3 jours », « 1 jour ».
  static String jours(int? nombre) {
    if (nombre == null) return '—';

    return '$nombre jour${nombre > 1 ? 's' : ''}';
  }
}
