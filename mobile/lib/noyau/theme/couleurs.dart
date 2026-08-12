import 'package:flutter/material.dart';

/// Jetons de couleur du thème « Horizon Ivoirien Mobile ».
///
/// Repris tels quels de la maquette (`horizon_ivoirien_mobile/DESIGN.md`), y
/// compris les noms Material 3. Les conserver permet de traduire un bloc de
/// maquette sans rien réinterpréter — et de repérer d'un coup d'œil une
/// couleur inventée en cours de route.
///
/// La palette mobile n'est pas celle du back office : le secondaire y est un
/// **terracotta** (#9d4400) et non l'ambre du web. C'est voulu — il ne sert
/// qu'aux actions urgentes, et doit trancher sur le vert en plein soleil.
class Couleurs {
  const Couleurs._();

  // Surfaces
  static const surface = Color(0xFFF7FAF9);
  static const surfaceDim = Color(0xFFD7DBDA);
  static const surfaceContainerLowest = Color(0xFFFFFFFF);
  static const surfaceContainerLow = Color(0xFFF1F4F3);
  static const surfaceContainer = Color(0xFFEBEEED);
  static const surfaceContainerHigh = Color(0xFFE6E9E8);
  static const surfaceContainerHighest = Color(0xFFE0E3E2);
  static const surfaceVariant = Color(0xFFE0E3E2);
  static const onSurface = Color(0xFF181C1C);
  static const onSurfaceVariant = Color(0xFF3E4945);
  static const inverseSurface = Color(0xFF2D3131);
  static const inverseOnSurface = Color(0xFFEEF1F0);

  // Contours
  static const outline = Color(0xFF6E7975);
  static const outlineVariant = Color(0xFFBEC9C4);

  // Primaire — vert émeraude, l'identité de l'agence
  static const primary = Color(0xFF005344);
  static const onPrimary = Color(0xFFFFFFFF);
  static const primaryContainer = Color(0xFF006D5B);
  static const onPrimaryContainer = Color(0xFF96EBD5);
  static const inversePrimary = Color(0xFF81D6C0);
  static const primaryFixed = Color(0xFF9DF3DC);
  static const primaryFixedDim = Color(0xFF81D6C0);
  static const onPrimaryFixed = Color(0xFF00201A);
  static const onPrimaryFixedVariant = Color(0xFF005143);

  // Secondaire — terracotta, réservé à l'urgence
  static const secondary = Color(0xFF9D4400);
  static const onSecondary = Color(0xFFFFFFFF);
  static const secondaryContainer = Color(0xFFFF8840);
  static const onSecondaryContainer = Color(0xFF692B00);
  static const secondaryFixed = Color(0xFFFFDBCA);
  static const secondaryFixedDim = Color(0xFFFFB68F);
  static const onSecondaryFixed = Color(0xFF331100);

  // Tertiaire — ardoise, pour l'information neutre
  static const tertiary = Color(0xFF42494B);
  static const onTertiary = Color(0xFFFFFFFF);
  static const tertiaryContainer = Color(0xFF5A6163);
  static const onTertiaryContainer = Color(0xFFD5DCDE);
  static const tertiaryFixed = Color(0xFFDDE4E6);

  // Erreur
  static const error = Color(0xFFBA1A1A);
  static const onError = Color(0xFFFFFFFF);
  static const errorContainer = Color(0xFFFFDAD6);
  static const onErrorContainer = Color(0xFF93000A);

  /// Couleurs de pôle — l'œil situe l'écran avant d'en lire le titre.
  ///
  /// Elles reprennent celles du back office : un client qui passe du site à
  /// l'application doit retrouver le même code.
  static const poleMarche = Color(0xFF005344);
  static const polePrestation = Color(0xFF1E40AF);
  static const poleLocation = Color(0xFF334155);

  /// Couleur du pôle désigné par son code API (`marche`, `prestation`,
  /// `location`). Un code inconnu retombe sur le tertiaire plutôt que de
  /// lever : une couleur manquante ne doit pas faire tomber un écran.
  static Color pole(String? code) => switch (code) {
        'marche' => poleMarche,
        'prestation' => polePrestation,
        'location' => poleLocation,
        _ => tertiary,
      };

  // ───────────────────────────────────────────────────────────────────────
  //  Extrémités de dégradé
  //
  //  La refonte visuelle éclaire chaque couleur de marque vers une seconde
  //  teinte. Ces jetons ne servent **que** de point d'arrivée : la couleur
  //  qui identifie un pôle ou un espace reste celle d'origine. Les employer
  //  seuls ferait dériver l'identité vers un vert plus clair que celui du
  //  back office et du site.
  // ───────────────────────────────────────────────────────────────────────

  /// Fin du dégradé primaire — vert émeraude éclairci.
  static const primaryDegrade = Color(0xFF00816C);

  /// Vert très sombre, départ des fonds pleins (écran de choix, en-têtes).
  static const primarySombre = Color(0xFF00201A);

  /// Vert profond intermédiaire, pour les textes sur fond menthe.
  static const primaryProfond = Color(0xFF00382E);

  /// Fin du dégradé menthe — le bloc « monnaie à rendre ».
  static const primaryFixedDegrade = Color(0xFF7FE6CB);

  /// Ardoise très sombre : départ des dégradés de l'espace collecteur.
  static const tertiarySombre = Color(0xFF181C1C);

  /// Fins des dégradés de pôle et du secondaire.
  static const polePrestationDegrade = Color(0xFF3B5FDB);
  static const poleLocationDegrade = Color(0xFF4B5C74);
  static const secondaryDegrade = Color(0xFFC25200);

  /// Fin du dégradé du pôle désigné par son code API.
  static Color poleDegrade(String? code) => switch (code) {
        'marche' => primaryDegrade,
        'prestation' => polePrestationDegrade,
        'location' => poleLocationDegrade,
        _ => tertiaryContainer,
      };
}
