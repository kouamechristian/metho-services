import 'package:flutter/material.dart';

import 'package:metho_services_mobile/noyau/theme/couleurs.dart';
import 'package:metho_services_mobile/noyau/theme/profondeur.dart';
import 'package:metho_services_mobile/noyau/theme/theme.dart';

/// Bouton « Continuer avec Google ».
///
/// ─────────────────────────────────────────────────────────────────────────
///  L'APPARENCE SUIT LES RÈGLES DE GOOGLE
///
///  Google impose la forme du bouton : son logo aux quatre couleurs, non
///  déformé, sur fond blanc ou sombre, avec un libellé de sa liste
///  (« Continuer avec Google » en est un).
///
///  La hauteur — 52 — est celle de [BoutonDegrade], qu'il accompagne : deux
///  boutons empilés de tailles différentes se voient tout de suite.
/// ─────────────────────────────────────────────────────────────────────────
class BoutonGoogle extends StatelessWidget {
  const BoutonGoogle({
    super.key,
    required this.libelle,
    this.surPression,
    this.enChargement = false,
  });

  final String libelle;
  final VoidCallback? surPression;
  final bool enChargement;

  @override
  Widget build(BuildContext context) {
    final actif = surPression != null && !enChargement;

    return Opacity(
      opacity: actif ? 1 : 0.5,
      child: Container(
        height: 52,
        decoration: BoxDecoration(
          color: Couleurs.surfaceContainerLowest,
          borderRadius: BorderRadius.circular(Rayons.bouton),
          border: Border.all(color: Couleurs.outlineVariant),
        ),
        child: Material(
          color: Colors.transparent,
          child: InkWell(
            onTap: actif ? surPression : null,
            borderRadius: BorderRadius.circular(Rayons.bouton),
            child: Center(
              child: enChargement
                  ? const SizedBox(
                      height: 20,
                      width: 20,
                      child: CircularProgressIndicator(strokeWidth: 2),
                    )
                  : Row(
                      mainAxisAlignment: MainAxisAlignment.center,
                      children: [
                        const LogoGoogle(taille: 20),
                        const SizedBox(width: Espace.sm + 2),
                        Flexible(
                          child: Text(
                            libelle,
                            textAlign: TextAlign.center,
                            style: const TextStyle(
                              color: Couleurs.onSurface,
                              fontSize: 14,
                              fontWeight: FontWeight.w700,
                            ),
                          ),
                        ),
                      ],
                    ),
            ),
          ),
        ),
      ),
    );
  }
}

/// Le logo Google, aux proportions imposées.
///
/// Décoratif : le libellé qui l'accompagne porte le sens, le logo n'est donc
/// pas annoncé aux lecteurs d'écran.
class LogoGoogle extends StatelessWidget {
  const LogoGoogle({super.key, required this.taille});

  final double taille;

  @override
  Widget build(BuildContext context) {
    return ExcludeSemantics(
      child: SizedBox(
        width: taille,
        height: taille,
        child: CustomPaint(painter: _PeintreLogoGoogle()),
      ),
    );
  }
}

/// Les quatre arcs du « G ».
///
/// ─────────────────────────────────────────────────────────────────────────
///  POURQUOI DES COORDONNÉES EN DUR PLUTÔT QU'UN SVG
///
///  Rendre du SVG en Flutter demande un paquet dédié, ses dépendances et son
///  cycle de mises à jour — pour un unique logo de vingt pixels. Écrire un
///  analyseur de chemins à la place serait pire : deux cents lignes dont une
///  erreur produirait un logo *presque* juste, que personne ne remarquerait.
///  (Le piège est réel : dans la syntaxe SVG, « -3.14.76 » vaut **deux**
///  nombres, un lecteur naïf n'en lit qu'un.)
///
///  Les chemins officiels ont donc été convertis **une fois**, hors ligne, en
///  coordonnées absolues. Ce qui suit est le résultat de cette conversion :
///  du code sans logique, qu'aucune entrée ne peut mettre en défaut. Le
///  repère est celui de la ressource de Google — un carré de 48 × 48 —, mis à
///  l'échelle au moment de peindre.
/// ─────────────────────────────────────────────────────────────────────────
class _PeintreLogoGoogle extends CustomPainter {
  static const double _repere = 48;

  static const _rouge = Color(0xFFEA4335);
  static const _bleu = Color(0xFF4285F4);
  static const _jaune = Color(0xFFFBBC05);
  static const _vert = Color(0xFF34A853);

  static final Path _arcRouge = Path()
    ..moveTo(24, 9.5)
    ..cubicTo(27.54, 9.5, 30.71, 10.72, 33.21, 13.1)
    ..lineTo(40.06, 6.25)
    ..cubicTo(35.9, 2.38, 30.47, 0, 24, 0)
    ..cubicTo(14.62, 0, 6.51, 5.38, 2.56, 13.22)
    ..lineTo(10.54, 19.41)
    ..cubicTo(12.43, 13.72, 17.74, 9.5, 24, 9.5)
    ..close();

  static final Path _arcBleu = Path()
    ..moveTo(46.98, 24.55)
    ..cubicTo(46.98, 22.98, 46.83, 21.46, 46.6, 20)
    ..lineTo(24, 20)
    ..lineTo(24, 29.02)
    ..lineTo(36.94, 29.02)
    ..cubicTo(36.36, 31.98, 34.68, 34.5, 32.16, 36.2)
    ..lineTo(39.89, 42.2)
    ..cubicTo(44.4, 38.02, 46.98, 31.84, 46.98, 24.55)
    ..close();

  static final Path _arcJaune = Path()
    ..moveTo(10.53, 28.59)
    ..cubicTo(10.05, 27.14, 9.77, 25.6, 9.77, 24)
    ..cubicTo(9.77, 22.4, 10.04, 20.86, 10.53, 19.41)
    ..lineTo(2.55, 13.22)
    ..cubicTo(0.92, 16.46, 0, 20.12, 0, 24)
    ..cubicTo(0, 27.88, 0.92, 31.54, 2.56, 34.78)
    ..lineTo(10.53, 28.59)
    ..close();

  static final Path _arcVert = Path()
    ..moveTo(24, 48)
    ..cubicTo(30.48, 48, 35.93, 45.87, 39.89, 42.19)
    ..lineTo(32.16, 36.19)
    ..cubicTo(30.01, 37.64, 27.24, 38.49, 24, 38.49)
    ..cubicTo(17.74, 38.49, 12.43, 34.27, 10.53, 28.58)
    ..lineTo(2.55, 34.77)
    ..cubicTo(6.51, 42.62, 14.62, 48, 24, 48)
    ..close();

  @override
  void paint(Canvas toile, Size taille) {
    toile.save();
    toile.scale(taille.width / _repere, taille.height / _repere);

    for (final (arc, couleur) in <(Path, Color)>[
      (_arcRouge, _rouge),
      (_arcBleu, _bleu),
      (_arcJaune, _jaune),
      (_arcVert, _vert),
    ]) {
      toile.drawPath(
        arc,
        Paint()
          ..color = couleur
          ..isAntiAlias = true,
      );
    }

    toile.restore();
  }

  @override
  bool shouldRepaint(covariant CustomPainter ancien) => false;
}
