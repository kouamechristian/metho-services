import 'package:flutter/material.dart';

import 'package:metho_services_mobile/noyau/theme/couleurs.dart';
import 'package:metho_services_mobile/noyau/theme/profondeur.dart';

/// Thème de l'application, monté sur les jetons de `DESIGN.md`.
///
/// ─────────────────────────────────────────────────────────────────────────
///  POURQUOI UN SCHÉMA ÉCRIT À LA MAIN
///
///  `ColorScheme.fromSeed()` déduirait toute la palette d'une seule couleur.
///  C'est commode, mais la maquette fixe **cinquante jetons** dont plusieurs
///  ne se déduisent pas du vert primaire — le terracotta secondaire, en
///  particulier. Laisser l'algorithme les inventer produirait une application
///  qui ne ressemble ni au back office ni au site.
/// ─────────────────────────────────────────────────────────────────────────
///
/// Les contraintes de terrain de la maquette sont appliquées ici, une fois,
/// plutôt que rappelées écran par écran :
///
///  • **48 px de hauteur minimale** sur tout ce qui se touche — un agent au
///    marché tape avec le pouce, parfois d'une seule main ;
///  • **le contraste ne repose jamais sur l'ombre** — une ombre douce
///    disparaît en plein soleil. Un en-tête reste un dégradé sombre, une
///    carte reste blanche sur fond gris, la monnaie à rendre reste du texte
///    presque noir sur menthe vive. L'ombre hiérarchise ; elle ne porte rien
///    à elle seule, et peut donc s'effacer sans qu'un écran devienne illisible ;
///  • **rayons larges** — 14 sur les contrôles, 16 sur les boutons, 18 à 20
///    sur les cartes. Voir `theme/profondeur.dart`, qui les rassemble avec les
///    dégradés et les ombres.
class ThemeMetho {
  const ThemeMetho._();

  /// Police unique. Montserrat est celle de la marque ; à défaut, Android
  /// retombe sur sa police système sans que rien ne casse.
  static const String _police = 'Montserrat';

  /// Rayons de la refonte visuelle. Voir `theme/profondeur.dart` pour le
  /// détail du changement de doctrine — ils étaient de 4 et 8.
  static const double _rayonControle = Rayons.controle;
  static const double _rayonBouton = Rayons.bouton;
  static const double _rayonCarte = Rayons.carte;

  /// Hauteur minimale d'une cible tactile (maquette : `touch-target-min`).
  static const double cibleTactileMin = 48;

  static ThemeData get clair {
    const schema = ColorScheme(
      brightness: Brightness.light,
      primary: Couleurs.primary,
      onPrimary: Couleurs.onPrimary,
      primaryContainer: Couleurs.primaryContainer,
      onPrimaryContainer: Couleurs.onPrimaryContainer,
      primaryFixed: Couleurs.primaryFixed,
      primaryFixedDim: Couleurs.primaryFixedDim,
      onPrimaryFixed: Couleurs.onPrimaryFixed,
      onPrimaryFixedVariant: Couleurs.onPrimaryFixedVariant,
      secondary: Couleurs.secondary,
      onSecondary: Couleurs.onSecondary,
      secondaryContainer: Couleurs.secondaryContainer,
      onSecondaryContainer: Couleurs.onSecondaryContainer,
      secondaryFixed: Couleurs.secondaryFixed,
      secondaryFixedDim: Couleurs.secondaryFixedDim,
      onSecondaryFixed: Couleurs.onSecondaryFixed,
      tertiary: Couleurs.tertiary,
      onTertiary: Couleurs.onTertiary,
      tertiaryContainer: Couleurs.tertiaryContainer,
      onTertiaryContainer: Couleurs.onTertiaryContainer,
      tertiaryFixed: Couleurs.tertiaryFixed,
      error: Couleurs.error,
      onError: Couleurs.onError,
      errorContainer: Couleurs.errorContainer,
      onErrorContainer: Couleurs.onErrorContainer,
      surface: Couleurs.surface,
      onSurface: Couleurs.onSurface,
      surfaceDim: Couleurs.surfaceDim,
      surfaceBright: Couleurs.surface,
      surfaceContainerLowest: Couleurs.surfaceContainerLowest,
      surfaceContainerLow: Couleurs.surfaceContainerLow,
      surfaceContainer: Couleurs.surfaceContainer,
      surfaceContainerHigh: Couleurs.surfaceContainerHigh,
      surfaceContainerHighest: Couleurs.surfaceContainerHighest,
      onSurfaceVariant: Couleurs.onSurfaceVariant,
      outline: Couleurs.outline,
      outlineVariant: Couleurs.outlineVariant,
      inverseSurface: Couleurs.inverseSurface,
      onInverseSurface: Couleurs.inverseOnSurface,
      inversePrimary: Couleurs.inversePrimary,
      shadow: Color(0xFF000000),
      scrim: Color(0xFF000000),
    );

    return ThemeData(
      useMaterial3: true,
      colorScheme: schema,
      fontFamily: _police,
      scaffoldBackgroundColor: schema.surface,
      textTheme: _typographie,

      // --- Barre de titre : pleine couleur, comme la maquette -------------
      appBarTheme: AppBarTheme(
        backgroundColor: schema.primary,
        foregroundColor: schema.onPrimary,
        elevation: 0,
        scrolledUnderElevation: 0,
        centerTitle: false,
        titleTextStyle: const TextStyle(
          fontFamily: _police,
          fontSize: 18,
          fontWeight: FontWeight.w600,
          color: Couleurs.onPrimary,
        ),
      ),

      // --- Cartes : blanches, sans bordure, l'ombre fait le relief --------
      cardTheme: CardThemeData(
        color: schema.surfaceContainerLowest,
        elevation: 0,
        margin: EdgeInsets.zero,
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(_rayonCarte),
        ),
      ),

      // --- Boutons --------------------------------------------------------
      filledButtonTheme: FilledButtonThemeData(style: _styleBouton()),
      elevatedButtonTheme: ElevatedButtonThemeData(style: _styleBouton()),
      outlinedButtonTheme: OutlinedButtonThemeData(
        style: _styleBouton().copyWith(
          side: const WidgetStatePropertyAll(
            BorderSide(color: Couleurs.primary, width: 1.5),
          ),
          foregroundColor: const WidgetStatePropertyAll(Couleurs.primary),
        ),
      ),
      textButtonTheme: TextButtonThemeData(
        style: TextButton.styleFrom(
          minimumSize: const Size(0, cibleTactileMin),
          foregroundColor: schema.primary,
          textStyle: const TextStyle(
            fontFamily: _police,
            fontWeight: FontWeight.w600,
            letterSpacing: 0.05 * 14,
          ),
        ),
      ),

      // --- Saisie : aplat au repos, cerné en couleur au focus -------------
      //
      // La maquette ne dessine aucune bordure sur un champ inactif : c'est le
      // fond gris qui en marque l'étendue. Le champ actif, lui, passe en blanc
      // et se cerne de 2 px de couleur. Le contraste entre les deux états est
      // ainsi porté par la surface entière et non par un liseré — visible d'un
      // coup d'œil, et sans dépendre de l'ombre.
      inputDecorationTheme: InputDecorationTheme(
        filled: true,
        fillColor: schema.surfaceContainerLow,
        contentPadding:
            const EdgeInsets.symmetric(horizontal: 16, vertical: 17),
        floatingLabelBehavior: FloatingLabelBehavior.auto,
        border: _bordureSaisie(Colors.transparent),
        enabledBorder: _bordureSaisie(Colors.transparent),
        focusedBorder: _bordureSaisie(Couleurs.primary, epaisseur: 2),
        errorBorder: _bordureSaisie(Couleurs.error, epaisseur: 1.5),
        focusedErrorBorder: _bordureSaisie(Couleurs.error, epaisseur: 2),
        labelStyle: const TextStyle(color: Couleurs.onSurfaceVariant),
      ),

      // --- Étiquettes d'état : pilule, teinte claire, texte foncé ---------
      chipTheme: ChipThemeData(
        backgroundColor: schema.surfaceContainerHigh,
        side: BorderSide.none,
        shape: const StadiumBorder(),
        labelStyle: const TextStyle(
          fontFamily: _police,
          fontSize: 12,
          fontWeight: FontWeight.w600,
        ),
        padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
      ),

      listTileTheme: const ListTileThemeData(
        minVerticalPadding: 12,
        contentPadding: EdgeInsets.symmetric(horizontal: 16, vertical: 4),
      ),

      dividerTheme: const DividerThemeData(
        color: Couleurs.outlineVariant,
        thickness: 1,
        space: 1,
      ),

      // Le terracotta ne sert qu'ici : l'action de terrain la plus fréquente.
      floatingActionButtonTheme: const FloatingActionButtonThemeData(
        backgroundColor: Couleurs.secondaryContainer,
        foregroundColor: Couleurs.onSecondaryContainer,
      ),

      navigationBarTheme: NavigationBarThemeData(
        backgroundColor: schema.surfaceContainerLowest,
        indicatorColor: Couleurs.primaryFixed,
        height: 68,
        elevation: 0,
        labelTextStyle: const WidgetStatePropertyAll(
          TextStyle(fontFamily: _police, fontSize: 12, fontWeight: FontWeight.w500),
        ),
      ),

      snackBarTheme: SnackBarThemeData(
        behavior: SnackBarBehavior.floating,
        backgroundColor: schema.inverseSurface,
        contentTextStyle: TextStyle(
          fontFamily: _police,
          color: schema.onInverseSurface,
        ),
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(_rayonControle),
        ),
      ),
    );
  }

  static ButtonStyle _styleBouton() => FilledButton.styleFrom(
        minimumSize: const Size.fromHeight(52),
        elevation: 0,
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(_rayonBouton),
        ),
        textStyle: const TextStyle(
          fontFamily: _police,
          fontSize: 14,
          fontWeight: FontWeight.w700,
          letterSpacing: 0.05 * 14,
        ),
      );

  static OutlineInputBorder _bordureSaisie(Color couleur, {double epaisseur = 1}) =>
      OutlineInputBorder(
        borderRadius: BorderRadius.circular(_rayonControle),
        borderSide: BorderSide(color: couleur, width: epaisseur),
      );

  /// Échelle typographique de la maquette.
  ///
  /// Les tailles sont **au-dessus des standards Material** : la maquette le
  /// demande explicitement pour l'usage en extérieur. Les étiquettes de donnée
  /// portent un interlettrage élargi, ce qui distingue « libellé » de
  /// « valeur » d'un coup d'œil, sans avoir à lire.
  static const TextTheme _typographie = TextTheme(
    headlineLarge: TextStyle(
      fontFamily: _police,
      fontSize: 28,
      fontWeight: FontWeight.w700,
      height: 34 / 28,
      letterSpacing: -0.02 * 28,
      color: Couleurs.onSurface,
    ),
    headlineMedium: TextStyle(
      fontFamily: _police,
      fontSize: 22,
      fontWeight: FontWeight.w600,
      height: 28 / 22,
      color: Couleurs.onSurface,
    ),
    titleLarge: TextStyle(
      fontFamily: _police,
      fontSize: 18,
      fontWeight: FontWeight.w600,
      height: 24 / 18,
      color: Couleurs.onSurface,
    ),
    bodyLarge: TextStyle(
      fontFamily: _police,
      fontSize: 16,
      height: 24 / 16,
      color: Couleurs.onSurface,
    ),
    bodyMedium: TextStyle(
      fontFamily: _police,
      fontSize: 14,
      height: 20 / 14,
      color: Couleurs.onSurface,
    ),
    labelLarge: TextStyle(
      fontFamily: _police,
      fontSize: 14,
      fontWeight: FontWeight.w600,
      height: 16 / 14,
      letterSpacing: 0.05 * 14,
      color: Couleurs.onSurfaceVariant,
    ),
    labelSmall: TextStyle(
      fontFamily: _police,
      fontSize: 12,
      fontWeight: FontWeight.w500,
      height: 16 / 12,
      color: Couleurs.onSurfaceVariant,
    ),
  );
}

/// Espacements de la maquette — base de 8 px.
///
/// Les nommer évite les « 17 » et les « 13 » qui s'accumulent quand chacun
/// choisit sa marge au jugé.
class Espace {
  const Espace._();

  static const double xs = 4;
  static const double sm = 8;
  static const double md = 16;
  static const double lg = 24;

  /// Marge extérieure de l'écran (maquette : `edge-margin`).
  static const double bord = 20;
}
