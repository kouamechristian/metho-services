import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:metho_services_mobile/noyau/theme/couleurs.dart';
import 'package:metho_services_mobile/noyau/theme/theme.dart';
import 'package:metho_services_mobile/client/widgets/recapitulatif.dart';

/// L'étape de vérification avant envoi.
///
/// ─────────────────────────────────────────────────────────────────────────
///  CE QU'ELLE DOIT GARANTIR
///
///  Une demande déposée engage une visite, un devis, ou immobilise un
///  véhicule ; la corriger après coup demande un appel téléphonique. Deux
///  propriétés comptent donc :
///
///  1. rien ne part **avant** que l'utilisateur ne valide ;
///  2. un envoi en cours ne peut pas être déclenché deux fois — un double
///     appui produirait deux dossiers identiques.
/// ─────────────────────────────────────────────────────────────────────────
void main() {
  Widget monter(Widget enfant) => MaterialApp(
        theme: ThemeMetho.clair,
        home: Scaffold(body: enfant),
      );

  Recapitulatif recap({
    required VoidCallback onValider,
    VoidCallback? onModifier,
    bool enCours = false,
    String? erreur,
    String? avertissement,
    List<LigneRecap>? lignes,
  }) =>
      Recapitulatif(
        titre: 'Récapitulatif',
        couleur: Couleurs.poleMarche,
        libelleValidation: 'Envoyer ma commande',
        enCours: enCours,
        erreur: erreur,
        avertissement: avertissement,
        onValider: onValider,
        onModifier: onModifier ?? () {},
        lignes: lignes ??
            const [
              LigneRecap('Budget confié', '25 000 F', enEvidence: true),
              LigneRecap('Livraison', 'Cocody Angré'),
            ],
      );

  testWidgets('les lignes saisies sont toutes affichées', (widgetTester) async {
    await widgetTester.pumpWidget(monter(recap(onValider: () {})));

    expect(find.text('Budget confié'), findsOneWidget);
    expect(find.text('25 000 F'), findsOneWidget);
    expect(find.text('Livraison'), findsOneWidget);
    expect(find.text('Cocody Angré'), findsOneWidget);
  });

  testWidgets('rien n\'est envoyé tant que l\'utilisateur n\'a pas validé',
      (widgetTester) async {
    var envois = 0;
    await widgetTester.pumpWidget(monter(recap(onValider: () => envois++)));

    // Le seul fait d'afficher l'écran ne doit rien déclencher.
    expect(envois, 0);
    expect(find.textContaining('Rien n\'est encore transmis'), findsOneWidget);
  });

  testWidgets('valider déclenche un envoi, et un seul', (widgetTester) async {
    var envois = 0;
    await widgetTester.pumpWidget(monter(recap(onValider: () => envois++)));

    await widgetTester.tap(find.text('ENVOYER MA COMMANDE'));
    await widgetTester.pump();

    expect(envois, 1);
  });

  testWidgets('un envoi en cours ne peut pas être relancé', (widgetTester) async {
    var envois = 0;
    await widgetTester
        .pumpWidget(monter(recap(onValider: () => envois++, enCours: true)));

    // Le libellé cède la place à l'indicateur : le bouton est désactivé, et
    // un second appui ne créerait pas un doublon.
    expect(find.byType(CircularProgressIndicator), findsOneWidget);
    expect(find.text('ENVOYER MA COMMANDE'), findsNothing);

    await widgetTester.tap(find.byType(FilledButton));
    await widgetTester.pump();

    expect(envois, 0, reason: 'Un double appui produirait deux dossiers.');
  });

  testWidgets('« Modifier » ramène au formulaire sans rien envoyer',
      (widgetTester) async {
    var envois = 0;
    var retours = 0;

    await widgetTester.pumpWidget(monter(recap(
      onValider: () => envois++,
      onModifier: () => retours++,
    )));

    await widgetTester.tap(find.text('Modifier ma demande'));
    await widgetTester.pump();

    expect(retours, 1);
    expect(envois, 0);
  });

  testWidgets('le refus du serveur s\'affiche sur cet écran',
      (widgetTester) async {
    await widgetTester.pumpWidget(monter(recap(
      onValider: () {},
      erreur: 'Le véhicule est déjà réservé sur cette période.',
    )));

    expect(find.text('Le véhicule est déjà réservé sur cette période.'),
        findsOneWidget);
  });

  testWidgets('l\'avertissement métier est rendu quand il est fourni',
      (widgetTester) async {
    await widgetTester.pumpWidget(monter(recap(
      onValider: () {},
      avertissement: 'Le budget confié n\'est pas notre revenu.',
    )));

    expect(find.textContaining('n\'est pas notre revenu'), findsOneWidget);
  });

  testWidgets('sans avertissement, aucun encart vide ne s\'affiche',
      (widgetTester) async {
    await widgetTester.pumpWidget(monter(recap(onValider: () {})));

    expect(find.byIcon(Icons.info_outline), findsNothing);
  });

  group('Écran de confirmation', () {
    testWidgets('la référence du dossier est mise en avant',
        (widgetTester) async {
      await widgetTester.pumpWidget(monter(DemandeDeposee(
        titre: 'Votre commande est enregistrée',
        reference: 'Commande n° 42',
        message: 'Un collecteur vous appellera.',
        couleur: Couleurs.poleMarche,
        rappel: 'Le budget confié reste votre argent.',
        onTerminer: () {},
      )));

      expect(find.text('Commande n° 42'), findsOneWidget);
      expect(find.textContaining('reste votre argent'), findsOneWidget);
      expect(find.byIcon(Icons.check_rounded), findsOneWidget);
    });

    testWidgets('le bouton de sortie appelle bien son rappel',
        (widgetTester) async {
      var sorties = 0;

      await widgetTester.pumpWidget(monter(DemandeDeposee(
        titre: 'Enregistrée',
        reference: 'n° 1',
        message: 'Message.',
        couleur: Couleurs.poleMarche,
        onTerminer: () => sorties++,
      )));

      await widgetTester.tap(find.text('VOIR MES DOSSIERS'));
      await widgetTester.pump();

      expect(sorties, 1);
    });
  });
}
