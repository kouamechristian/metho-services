plugins {
    id("com.android.application")
    id("kotlin-android")
    // The Flutter Gradle Plugin must be applied after the Android and Kotlin Gradle plugins.
    id("dev.flutter.flutter-gradle-plugin")
}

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

    buildTypes {
        release {
            // TODO: Add your own signing config for the release build.
            // Signing with the debug keys for now, so `flutter run --release` works.
            signingConfig = signingConfigs.getByName("debug")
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
