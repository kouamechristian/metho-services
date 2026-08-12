/// Paramètres qui changent d'un poste à l'autre.
///
/// ─────────────────────────────────────────────────────────────────────────
///  POURQUOI `--dart-define` ET NON UN FICHIER
///
///  Un fichier de configuration lu à l'exécution finirait par être commité
///  avec l'adresse d'un poste précis, et le suivant passerait une heure à
///  comprendre pourquoi l'application ne joint rien. `--dart-define` est
///  compilé dans le binaire : chaque développeur passe la sienne, et rien ne
///  traîne dans le dépôt.
/// ─────────────────────────────────────────────────────────────────────────
class Environnement {
  const Environnement._();

  /// Racine de l'API.
  ///
  /// Le défaut vise le poste de développement **sur le réseau local**, et non
  /// `localhost` : depuis un téléphone branché en USB, `localhost` désigne le
  /// téléphone lui-même. C'est l'erreur qui coûte le plus de temps quand on
  /// débute sur appareil physique.
  ///
  /// Pour un autre poste :
  ///
  ///     flutter run --dart-define=API_BASE_URL=http://192.168.1.42/metho-services/public
  ///
  /// Pour la version web servie par Symfony, la valeur est **relative**
  /// (`/metho-services/public`) : la page et l'API partagent alors la même
  /// origine, et le navigateur n'a aucun contrôle CORS à faire.
  ///
  /// Le défaut ci-dessous suit le bail DHCP du poste : s'il change, c'est la
  /// première chose à vérifier quand l'application ne joint plus rien.
  static const String urlApi = String.fromEnvironment(
    'API_BASE_URL',
    defaultValue: 'http://192.168.1.68/metho-services/public',
  );

  /// Identifiant client **serveur** du projet Google, pour la connexion par
  /// compte Google.
  ///
  /// ───────────────────────────────────────────────────────────────────────
  ///  POURQUOI L'IDENTIFIANT « WEB » ET NON CELUI D'ANDROID
  ///
  ///  Le SDK Google produit un jeton d'identité destiné (`aud`) à
  ///  l'identifiant qu'on lui désigne par `serverClientId`. En lui passant
  ///  l'identifiant **web** — celui que le serveur Symfony connaît sous
  ///  `GOOGLE_OAUTH_CLIENT_ID` —, le jeton est émis pour lui, et le serveur
  ///  l'accepte sans configuration supplémentaire.
  ///
  ///  L'identifiant Android existe et reste nécessaire côté console Google
  ///  (c'est lui qui porte l'empreinte SHA-1 de la signature), mais il n'a pas
  ///  à figurer ici : ce n'est pas lui qu'on nomme comme destinataire.
  ///
  ///  iOS fait exception — son SDK émet pour l'identifiant iOS. C'est à quoi
  ///  sert `GOOGLE_OAUTH_AUDIENCES` côté serveur. Voir docs/connexion-google.md.
  /// ───────────────────────────────────────────────────────────────────────
  ///
  ///     flutter run --dart-define=GOOGLE_SERVER_CLIENT_ID=123-xxx.apps.googleusercontent.com
  ///
  /// Vide — le défaut — désactive la fonctionnalité : le bouton ne s'affiche
  /// pas, exactement comme le site web sans identifiants. Une application de
  /// développement se lance donc sans ouvrir de projet Google.
  static const String identifiantClientGoogle = String.fromEnvironment(
    'GOOGLE_SERVER_CLIENT_ID',
  );

  /// La connexion par Google est-elle utilisable sur cette compilation ?
  static bool get googleEstConfigure => identifiantClientGoogle.isNotEmpty;

  /// Délais réseau.
  ///
  /// Larges à dessein : une connexion mobile ivoirienne en bord de réseau met
  /// facilement plusieurs secondes à établir la liaison. Couper à 3 s
  /// afficherait une erreur là où il n'y a qu'une attente.
  static const Duration delaiConnexion = Duration(seconds: 15);
  static const Duration delaiReception = Duration(seconds: 30);

  /// Vrai quand l'API est jointe en clair (HTTP).
  ///
  /// Toléré en développement seulement — le manifeste Android n'autorise le
  /// trafic en clair que dans la variante `debug`. Sert ici à afficher un
  /// avertissement visible plutôt qu'à laisser croire que c'est normal.
  static bool get estEnClair => urlApi.startsWith('http://');
}
