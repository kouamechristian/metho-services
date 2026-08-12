import 'package:flutter/material.dart';

import 'package:metho_services_mobile/noyau/theme/couleurs.dart';

/// Rayons, dégradés et ombres de la refonte visuelle.
///
/// ═════════════════════════════════════════════════════════════════════════
///  UN CHANGEMENT DE DOCTRINE, PAS UN AJOUT
///
///  Le thème d'origine posait « bordures plutôt qu'ombres, rayon 4 sur les
///  contrôles et 8 sur les cartes », au motif qu'une ombre douce disparaît en
///  plein soleil. La maquette retenue prend le parti inverse : cartes
///  flottantes, rayons larges, profondeur douce.
///
///  Ce que la maquette conserve, et qui rend le pari tenable : le contraste
///  ne repose jamais sur l'ombre seule. Un en-tête reste un aplat sombre, une
///  carte reste blanche sur fond gris, la monnaie à rendre reste du texte
///  presque noir sur menthe vive. L'ombre ajoute de la hiérarchie ; elle n'en
///  porte aucune à elle seule. Elle peut donc s'effacer au soleil sans qu'un
///  écran devienne illisible.
///
///  Les valeurs sont transposées telles quelles depuis le CSS de la maquette.
///  En CSS, `0 8px 20px -12px` se lit décalage vertical, flou, étalement — ce
///  qui donne en Flutter `offset: Offset(0, 8)`, `blurRadius: 20`,
///  `spreadRadius: -12`.
/// ═════════════════════════════════════════════════════════════════════════
class Rayons {
  const Rayons._();

  /// Champs de saisie et petits blocs.
  static const double controle = 14;

  /// Boutons pleins et carrés d'icône.
  static const double bouton = 16;

  /// Cartes de liste — dossiers, missions.
  static const double carteCompacte = 18;

  /// Cartes de contenu — blocs d'un écran de détail.
  static const double carte = 20;

  /// Cartes mises en avant — sélection d'espace.
  static const double carteHaute = 22;

  /// Feuille blanche qui remonte sur l'en-tête dégradé.
  static const double feuille = 28;

  /// Pastilles de statut et boutons flottants : assez grand pour que le
  /// rayon soit toujours la moitié de la hauteur, quelle que soit celle-ci.
  static const double pastille = 100;
}

/// Les dégradés de marque.
class Degrades {
  const Degrades._();

  /// Sens commun à tous les dégradés de la maquette : du haut-gauche vers le
  /// bas-droite. L'uniformiser évite que deux cartes voisines paraissent
  /// éclairées par deux soleils différents.
  static const _debut = Alignment.topLeft;
  static const _fin = Alignment.bottomRight;

  static LinearGradient de(Color debut, Color fin) => LinearGradient(
        begin: _debut,
        end: _fin,
        colors: [debut, fin],
      );

  /// Vert de marque — espace client, pôle Marché.
  static const primaire = LinearGradient(
    begin: _debut,
    end: _fin,
    colors: [Couleurs.primary, Couleurs.primaryDegrade],
  );

  /// Ardoise — espace collecteur.
  ///
  /// Le terracotta n'y figure pas : la maquette le réserve à l'urgence, et
  /// l'employer comme couleur d'espace lui ferait perdre ce sens précis au
  /// moment même où une alerte en aurait besoin.
  static const ardoise = LinearGradient(
    begin: _debut,
    end: _fin,
    colors: [Couleurs.tertiarySombre, Couleurs.tertiary],
  );

  /// Fond plein de l'écran d'ouverture : plus sombre, plus profond.
  static const profond = LinearGradient(
    begin: Alignment.topCenter,
    end: Alignment.bottomRight,
    colors: [
      Couleurs.primarySombre,
      Couleurs.primary,
      Couleurs.primaryContainer,
    ],
    stops: [0, 0.55, 1],
  );

  /// Menthe — le bloc de la monnaie à rendre, des deux côtés.
  static const menthe = LinearGradient(
    begin: _debut,
    end: _fin,
    colors: [Couleurs.primaryFixed, Couleurs.primaryFixedDegrade],
  );

  /// Terracotta — l'action d'appel, et elle seule.
  static const urgence = LinearGradient(
    begin: _debut,
    end: _fin,
    colors: [Couleurs.secondary, Couleurs.secondaryDegrade],
  );

  /// Dégradé du pôle désigné par son code API.
  static LinearGradient pole(String? code) =>
      de(Couleurs.pole(code), Couleurs.poleDegrade(code));
}

/// Les ombres.
class Ombres {
  const Ombres._();

  /// Carte posée sur le fond de l'écran.
  static const List<BoxShadow> carte = [
    BoxShadow(
      color: Color(0x1F000000),
      offset: Offset(0, 8),
      blurRadius: 20,
      spreadRadius: -12,
    ),
  ];

  /// Carte teintée de la couleur qu'elle porte : l'ombre reprend cette
  /// couleur au lieu du noir. C'est ce qui donne l'impression que la carte
  /// est éclairée plutôt que posée sur un calque gris.
  static List<BoxShadow> carteTeintee(Color teinte) => [
        BoxShadow(
          color: teinte.withValues(alpha: 0.28),
          offset: const Offset(0, 10),
          blurRadius: 22,
          spreadRadius: -12,
        ),
      ];

  /// Bouton plein : ombre franche, dans sa propre couleur.
  static List<BoxShadow> bouton(Color teinte) => [
        BoxShadow(
          color: teinte.withValues(alpha: 0.5),
          offset: const Offset(0, 12),
          blurRadius: 22,
          spreadRadius: -10,
        ),
      ];

  /// Élément posé sur un fond sombre — carte de l'écran de choix, encart
  /// remontant sur un en-tête.
  static List<BoxShadow> flottant(Color teinte) => [
        BoxShadow(
          color: teinte.withValues(alpha: 0.45),
          offset: const Offset(0, 18),
          blurRadius: 38,
          spreadRadius: -12,
        ),
      ];

  /// Feuille blanche qui remonte par-dessus l'en-tête : l'ombre porte vers le
  /// **haut**, puisque c'est ce bord qui chevauche.
  static const List<BoxShadow> feuille = [
    BoxShadow(
      color: Color(0x14002018),
      offset: Offset(0, -12),
      blurRadius: 30,
    ),
  ];
}
