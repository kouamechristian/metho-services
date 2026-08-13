import java.util.Properties

plugins {
    id("com.android.application")
    id("kotlin-android")
    // The Flutter Gradle Plugin must be applied after the Android and Kotlin Gradle plugins.
    id("dev.flutter.flutter-gradle-plugin")
}

// Cle de signature des binaires distribues.
//
// Le fichier `android/key.properties` n'est pas versionne : il porte le mot de
// passe du magasin de cles. Sur un poste qui ne l'a pas — une machine
// d'integration, un depot fraichement clone —, la compilation ne doit pas
// echouer pour autant : elle retombe sur la cle de debogage (voir plus bas), et
// produit un binaire installable mais NON distribuable.
val proprietesSignature = Properties().apply {
    val fichier = rootProject.file("key.properties")
    if (fichier.exists()) fichier.inputStream().use { load(it) }
}

val signatureDisponible = proprietesSignature.containsKey("storeFile")

android {
    namespace = "ci.methoservices.metho_services_mobile"
    compileSdk = flutter.compileSdkVersion
    ndkVersion = flutter.ndkVersion

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17

        // Exige par flutter_local_notifications : le greffon s'appuie sur
        // java.time, absent des API Android anterieures a 26. Le desucrage
        // reecrit ces appels pour qu'ils fonctionnent des l'API 24, notre
        // plancher.
        isCoreLibraryDesugaringEnabled = true
    }

    kotlinOptions {
        jvmTarget = JavaVersion.VERSION_17.toString()
    }

    // Les deux applications.
    //
    // Elles portent des `applicationId` distincts, et c'est le point
    // essentiel : Android identifie une application par cet identifiant et
    // par rien d'autre. S'il etait partage, installer le collecteur
    // desinstallerait le client — un agent qui est aussi client ne pourrait
    // pas avoir les deux sur son telephone.
    //
    // Chaque variante se construit avec son propre point d'entree Dart :
    //
    //     flutter build apk --flavor client     -t lib/main_client.dart
    //     flutter build apk --flavor collecteur -t lib/main_collecteur.dart
    //
    // Des lors que des variantes existent, Flutter exige `--flavor` : une
    // commande sans lui echoue au lieu de produire un binaire au hasard.
    flavorDimensions += "espace"

    productFlavors {
        create("client") {
            dimension = "espace"
            applicationId = "ci.methoservices.client"
            // Repris par le manifeste via `@string/nom_application`.
            resValue("string", "nom_application", "Metho Services")
        }

        create("collecteur") {
            dimension = "espace"
            applicationId = "ci.methoservices.collecteur"
            resValue("string", "nom_application", "Metho Collecteur")
        }
    }

    defaultConfig {
        // You can update the following values to match your application needs.
        // For more information, see: https://flutter.dev/to/review-gradle-config.
        // Laisse au defaut de Flutter, aujourd'hui l'API 24. Le stockage
        // securise exige le Keystore introduit en API 23 : le defaut passe
        // donc largement. A verifier si ce plancher venait a etre abaisse —
        // en dessous de 23, les jetons seraient ecrits en clair.
        minSdk = flutter.minSdkVersion
        targetSdk = flutter.targetSdkVersion
        versionCode = flutter.versionCode
        versionName = flutter.versionName
    }

    signingConfigs {
        if (signatureDisponible) {
            create("distribution") {
                // Chemin relatif au dossier `android/`, la ou vit
                // `key.properties` : c'est le seul repere stable entre un
                // poste de developpement et une machine de compilation.
                storeFile = rootProject.file(proprietesSignature.getProperty("storeFile"))
                storePassword = proprietesSignature.getProperty("storePassword")
                keyAlias = proprietesSignature.getProperty("keyAlias")
                keyPassword = proprietesSignature.getProperty("keyPassword")
            }
        }
    }

    buildTypes {
        release {
            // La cle de debogage est partagee par tous les SDK Android du
            // monde : un APK qui en porte la signature peut etre remplace par
            // n'importe qui. Elle ne sert donc qu'a garder `flutter run
            // --release` utilisable sur un poste sans `key.properties` — la
            // compilation avertit alors, et le binaire ne doit pas sortir.
            signingConfig = if (signatureDisponible) {
                signingConfigs.getByName("distribution")
            } else {
                logger.warn(
                    "ATTENTION : android/key.properties absent — la variante " +
                        "release sera signee avec la cle de DEBOGAGE et ne doit pas " +
                        "etre distribuee. Voir docs/deploiement.md."
                )
                signingConfigs.getByName("debug")
            }
        }
    }
}

dependencies {
    // Bibliotheque de desucrage, cf. `isCoreLibraryDesugaringEnabled`.
    coreLibraryDesugaring("com.android.tools:desugar_jdk_libs:2.1.5")
}

flutter {
    source = "../.."
}
