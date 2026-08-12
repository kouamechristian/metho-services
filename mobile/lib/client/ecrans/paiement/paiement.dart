import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:url_launcher/url_launcher.dart';

import 'package:metho_services_mobile/noyau/api/erreur_api.dart';
import 'package:metho_services_mobile/client/modeles/paiement.dart';
import 'package:metho_services_mobile/client/depots/depot_paiements.dart';
import 'package:metho_services_mobile/noyau/theme/couleurs.dart';
import 'package:metho_services_mobile/noyau/theme/formats.dart';
import 'package:metho_services_mobile/noyau/theme/theme.dart';

/// Ce qu'il faut savoir pour lancer un paiement.
class DemandeDePaiement {
  const DemandeDePaiement({
    required this.pole,
    required this.dossierId,
    required this.montant,
    required this.intitule,
    this.telephone,
  });

  final String pole;
  final int dossierId;
  final int montant;

  /// Ce que le client règle — « Commande n°42 ».
  final String intitule;

  /// Numéro déjà connu du dossier, proposé par défaut.
  final String? telephone;
}

enum _Etape { choix, attente, resolu }

/// Paiement par mobile money.
///
/// ─────────────────────────────────────────────────────────────────────────
///  LE DÉROULÉ, ET POURQUOI IL EST AINSI
///
///  1. Le client choisit l'opérateur et confirme le numéro.
///  2. L'application demande au serveur d'initier — le serveur parle à
///     l'opérateur et rend une URL de confirmation.
///  3. L'application **ouvre cette URL** dans le navigateur ou l'application
///     de l'opérateur, et attend.
///  4. Pendant ce temps, elle interroge le serveur. C'est l'opérateur qui
///     notifie le serveur par webhook ; le téléphone, lui, ne reçoit rien et
///     ne peut donc qu'aller demander.
///
///  Rien n'est encaissé tant que l'opérateur n'a pas confirmé au serveur.
///  L'écran ne dit jamais « payé » avant cette confirmation — un « merci »
///  affiché trop tôt sur un paiement qui échoue est pire que pas de message
///  du tout.
/// ─────────────────────────────────────────────────────────────────────────
class EcranPaiement extends ConsumerStatefulWidget {
  const EcranPaiement({super.key, required this.demande});

  final DemandeDePaiement demande;

  @override
  ConsumerState<EcranPaiement> createState() => _EcranPaiementState();
}

class _EcranPaiementState extends ConsumerState<EcranPaiement> {
  final _formulaire = GlobalKey<FormState>();
  late final TextEditingController _telephone =
      TextEditingController(text: widget.demande.telephone ?? '');

  _Etape _etape = _Etape.choix;
  MoyenPaiement _moyen = MoyenPaiement.wave;
  Paiement? _paiement;
  bool _enCours = false;
  String? _erreur;

  /// L'URL de l'opérateur a-t-elle déjà été ouverte ?
  ///
  /// Sans ce drapeau, chaque reconstruction du widget pendant l'attente
  /// rouvrirait le navigateur — l'écran deviendrait inutilisable.
  bool _urlOuverte = false;

  @override
  void dispose() {
    _telephone.dispose();
    super.dispose();
  }

  Future<void> _initier() async {
    if (!_formulaire.currentState!.validate()) return;

    setState(() {
      _enCours = true;
      _erreur = null;
    });

    try {
      final paiement = await ref.read(depotPaiementsProvider).initier(
            pole: widget.demande.pole,
            dossierId: widget.demande.dossierId,
            montant: widget.demande.montant,
            moyen: _moyen,
            telephone: _telephone.text,
          );

      if (!mounted) return;

      setState(() {
        _paiement = paiement;
        _etape = _Etape.attente;
      });

      await _ouvrirLaPageOperateur(paiement);
    } on ErreurApi catch (echec) {
      if (!mounted) return;

      setState(() {
        // 503 : la passerelle n'est pas configurée sur le serveur. Le dire
        // clairement évite que le client s'acharne sur un bouton mort.
        _erreur = echec.codeHttp == 503
            ? '${echec.libelleOperateurIndisponible(_moyen.libelle)} '
                'Réglez en espèces au collecteur, ou essayez un autre opérateur.'
            : echec.message;
      });
    } finally {
      if (mounted) setState(() => _enCours = false);
    }
  }

  Future<void> _ouvrirLaPageOperateur(Paiement paiement) async {
    final url = paiement.urlPaiement;

    if (url == null || url.isEmpty || _urlOuverte) return;

    _urlOuverte = true;
    final cible = Uri.tryParse(url);

    if (cible == null) return;

    // `externalApplication` privilégie l'application de l'opérateur si elle
    // est installée : le client y est déjà authentifié, et n'a plus qu'à
    // confirmer.
    final ouverte =
        await launchUrl(cible, mode: LaunchMode.externalApplication);

    if (!ouverte && mounted) {
      setState(() => _erreur =
          "Impossible d'ouvrir la page de $_moyen. Vérifiez que l'application "
          "de l'opérateur est installée.");
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: const Text('Paiement'),
        // Quitter pendant l'attente n'annule rien : le règlement suit son
        // cours côté serveur. Autant laisser sortir.
        automaticallyImplyLeading: _etape != _Etape.resolu,
      ),
      body: switch (_etape) {
        _Etape.choix => _choix(),
        _Etape.attente => _attente(),
        _Etape.resolu => _resolu(),
      },
    );
  }

  // -----------------------------------------------------------------
  // Étape 1 — l'opérateur et le numéro
  // -----------------------------------------------------------------

  Widget _choix() {
    final textes = Theme.of(context).textTheme;

    return Form(
      key: _formulaire,
      child: ListView(
        padding: const EdgeInsets.all(Espace.bord),
        children: [
          Container(
            padding: const EdgeInsets.all(Espace.md),
            decoration: BoxDecoration(
              color: Couleurs.surfaceContainerLow,
              borderRadius: BorderRadius.circular(8),
            ),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(widget.demande.intitule, style: textes.labelSmall),
                const SizedBox(height: Espace.xs),
                Text('Montant à régler', style: textes.labelSmall),
                Text(Formats.montant(widget.demande.montant),
                    style: textes.headlineLarge),
              ],
            ),
          ),
          const SizedBox(height: Espace.lg),

          if (_erreur != null) ...[
            _Bandeau(message: _erreur!),
            const SizedBox(height: Espace.md),
          ],

          Text('Choisissez votre opérateur', style: textes.labelLarge),
          const SizedBox(height: Espace.sm),
          for (final moyen in MoyenPaiement.mobiles)
            Padding(
              padding: const EdgeInsets.only(bottom: Espace.sm),
              child: _ChoixOperateur(
                moyen: moyen,
                retenu: _moyen == moyen,
                onTap: () => setState(() => _moyen = moyen),
              ),
            ),

          const SizedBox(height: Espace.md),
          TextFormField(
            controller: _telephone,
            keyboardType: TextInputType.phone,
            inputFormatters: [
              FilteringTextInputFormatter.allow(RegExp(r'[0-9 +().-]')),
            ],
            decoration: InputDecoration(
              labelText: 'Numéro ${_moyen.libelle}',
              helperText: 'Le compte qui sera débité.',
              prefixIcon: const Icon(Icons.smartphone),
            ),
            validator: (valeur) =>
                (valeur ?? '').replaceAll(RegExp(r'\D'), '').length < 8
                    ? 'Numéro trop court.'
                    : null,
          ),

          const SizedBox(height: Espace.lg),
          FilledButton(
            style: FilledButton.styleFrom(backgroundColor: _moyen.couleur),
            onPressed: _enCours ? null : _initier,
            child: _enCours
                ? const SizedBox(
                    height: 20,
                    width: 20,
                    child: CircularProgressIndicator(
                        strokeWidth: 2, color: Colors.white))
                : Text('PAYER ${Formats.montant(widget.demande.montant)}'),
          ),
          const SizedBox(height: Espace.md),
          Text(
            'Vous serez redirigé vers ${_moyen.libelle} pour confirmer. Rien '
            "n'est débité tant que vous n'avez pas validé chez l'opérateur.",
            style: textes.labelSmall,
            textAlign: TextAlign.center,
          ),
        ],
      ),
    );
  }

  // -----------------------------------------------------------------
  // Étape 2 — l'attente de la confirmation
  // -----------------------------------------------------------------

  Widget _attente() {
    final paiement = _paiement!;
    final attente = ref.watch(attenteReglementProvider(paiement.id));
    final textes = Theme.of(context).textTheme;

    // Dès que l'opérateur a tranché, on passe à l'écran d'issue.
    ref.listen(attenteReglementProvider(paiement.id), (_, suivant) {
      final valeur = suivant.valueOrNull;

      if (valeur != null && valeur.estResolu && mounted) {
        setState(() {
          _paiement = valeur;
          _etape = _Etape.resolu;
        });
      }
    });

    final expire = attente.hasValue &&
        !attente.value!.estResolu &&
        attente.isLoading == false;

    return Padding(
      padding: const EdgeInsets.all(Espace.bord),
      child: Column(
        mainAxisAlignment: MainAxisAlignment.center,
        children: [
          SizedBox(
            height: 64,
            width: 64,
            child: CircularProgressIndicator(
                strokeWidth: 3, color: _moyen.couleur),
          ),
          const SizedBox(height: Espace.lg),
          Text('Confirmez sur ${_moyen.libelle}',
              style: textes.headlineMedium, textAlign: TextAlign.center),
          const SizedBox(height: Espace.sm),
          Text(
            'Validez le paiement de ${Formats.montant(paiement.montant)} dans '
            "l'application ${_moyen.libelle}, puis revenez ici.",
            style: textes.bodyMedium?.copyWith(color: Couleurs.onSurfaceVariant),
            textAlign: TextAlign.center,
          ),
          if (paiement.reference != null) ...[
            const SizedBox(height: Espace.md),
            Text('Référence : ${paiement.reference}', style: textes.labelSmall),
          ],
          const SizedBox(height: Espace.lg),

          if (paiement.urlPaiement != null)
            OutlinedButton.icon(
              onPressed: () {
                _urlOuverte = false;
                _ouvrirLaPageOperateur(paiement);
              },
              icon: const Icon(Icons.open_in_new),
              label: Text('Rouvrir ${_moyen.libelle}'),
            ),

          if (expire) ...[
            const SizedBox(height: Espace.lg),
            Container(
              padding: const EdgeInsets.all(Espace.md),
              decoration: BoxDecoration(
                color: Couleurs.surfaceContainerLow,
                borderRadius: BorderRadius.circular(4),
              ),
              child: Text(
                "Nous n'avons pas encore reçu la confirmation de l'opérateur. "
                'Elle peut arriver dans les prochaines minutes : le règlement '
                'apparaîtra alors sur votre commande.',
                style: textes.bodyMedium
                    ?.copyWith(color: Couleurs.onSurfaceVariant),
                textAlign: TextAlign.center,
              ),
            ),
            const SizedBox(height: Espace.md),
            TextButton(
              onPressed: () => context.pop(),
              child: const Text('Revenir à ma commande'),
            ),
          ],
        ],
      ),
    );
  }

  // -----------------------------------------------------------------
  // Étape 3 — l'issue
  // -----------------------------------------------------------------

  Widget _resolu() {
    final paiement = _paiement!;
    final textes = Theme.of(context).textTheme;
    final reussi = paiement.estConfirme;

    return Padding(
      padding: const EdgeInsets.all(Espace.bord),
      child: Column(
        mainAxisAlignment: MainAxisAlignment.center,
        children: [
          Container(
            height: 72,
            width: 72,
            decoration: BoxDecoration(
              color: (reussi ? Couleurs.poleMarche : Couleurs.error)
                  .withValues(alpha: 0.12),
              shape: BoxShape.circle,
            ),
            child: Icon(
              reussi ? Icons.check_rounded : Icons.close_rounded,
              size: 40,
              color: reussi ? Couleurs.poleMarche : Couleurs.error,
            ),
          ),
          const SizedBox(height: Espace.lg),
          Text(reussi ? 'Paiement confirmé' : 'Paiement non abouti',
              style: textes.headlineMedium, textAlign: TextAlign.center),
          const SizedBox(height: Espace.sm),
          Text(
            reussi
                ? '${Formats.montant(paiement.montant)} reçus par '
                    '${paiement.moyenLibelle ?? _moyen.libelle}.'
                : paiement.motifEchec ??
                    "L'opérateur n'a pas validé le paiement. Rien n'a été "
                        'débité.',
            style: textes.bodyMedium?.copyWith(color: Couleurs.onSurfaceVariant),
            textAlign: TextAlign.center,
          ),
          if (paiement.reference != null) ...[
            const SizedBox(height: Espace.md),
            Text('Référence : ${paiement.reference}', style: textes.labelSmall),
          ],
          const SizedBox(height: Espace.lg * 1.5),
          FilledButton(
            onPressed: () => context.pop(reussi),
            child: const Text('RETOUR À MA COMMANDE'),
          ),
          if (!reussi) ...[
            const SizedBox(height: Espace.sm),
            OutlinedButton(
              onPressed: () => setState(() {
                _etape = _Etape.choix;
                _paiement = null;
                _urlOuverte = false;
                _erreur = null;
              }),
              child: const Text('Réessayer'),
            ),
          ],
        ],
      ),
    );
  }
}

class _ChoixOperateur extends StatelessWidget {
  const _ChoixOperateur({
    required this.moyen,
    required this.retenu,
    required this.onTap,
  });

  final MoyenPaiement moyen;
  final bool retenu;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    return InkWell(
      onTap: onTap,
      borderRadius: BorderRadius.circular(8),
      child: Container(
        constraints:
            const BoxConstraints(minHeight: ThemeMetho.cibleTactileMin + 8),
        padding: const EdgeInsets.all(Espace.md),
        decoration: BoxDecoration(
          color: retenu
              ? moyen.couleur.withValues(alpha: 0.08)
              : Couleurs.surfaceContainerLowest,
          borderRadius: BorderRadius.circular(8),
          border: Border.all(
            color: retenu ? moyen.couleur : Couleurs.outlineVariant,
            width: retenu ? 2 : 1,
          ),
        ),
        child: Row(
          children: [
            Container(
              height: 36,
              width: 36,
              decoration: BoxDecoration(
                color: moyen.couleur,
                borderRadius: BorderRadius.circular(6),
              ),
              child: const Icon(Icons.account_balance_wallet,
                  color: Colors.white, size: 20),
            ),
            const SizedBox(width: Espace.md),
            Expanded(
              child: Text(moyen.libelle,
                  style: Theme.of(context).textTheme.bodyLarge?.copyWith(
                      fontWeight:
                          retenu ? FontWeight.w700 : FontWeight.w500)),
            ),
            Icon(
              retenu ? Icons.radio_button_checked : Icons.radio_button_unchecked,
              color: retenu ? moyen.couleur : Couleurs.outline,
            ),
          ],
        ),
      ),
    );
  }
}

class _Bandeau extends StatelessWidget {
  const _Bandeau({required this.message});

  final String message;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.all(Espace.md),
      decoration: BoxDecoration(
        color: Couleurs.errorContainer,
        borderRadius: BorderRadius.circular(4),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const Icon(Icons.error_outline,
              size: 20, color: Couleurs.onErrorContainer),
          const SizedBox(width: Espace.sm),
          Expanded(
            child: Text(message,
                style: const TextStyle(color: Couleurs.onErrorContainer)),
          ),
        ],
      ),
    );
  }
}
