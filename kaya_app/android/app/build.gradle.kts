import java.util.Base64
import java.util.Properties

plugins {
    id("com.android.application")
    // The Flutter Gradle Plugin must be applied after the Android and Kotlin Gradle plugins.
    id("dev.flutter.flutter-gradle-plugin")
}

/*
    The upload key for Google Play, read from android/key.properties.

    That file and the keystore it names are gitignored and live only on the
    machine that builds releases - lose them and Play support has to reset
    the upload key.

    Used only for the Play bundle, built with --dart-define=KAYA_PLAY=true. The tester
    APK on GitHub stays on the debug key: Android refuses an update signed
    with a different key ("App not installed"), and Google Sign-In is
    registered to the debug key's fingerprint.
*/
val keystoreProperties = Properties().apply {
    val file = rootProject.file("key.properties")
    if (file.exists()) file.inputStream().use { load(it) }
}
// One switch for the app and for Gradle, so the two cannot disagree.
val isPlayBuild = (project.findProperty("dart-defines") as String?).orEmpty().split(",")
    .any { it.isNotEmpty() && String(Base64.getDecoder().decode(it)) == "KAYA_PLAY=true" }
val hasUploadKey = isPlayBuild && keystoreProperties.getProperty("storeFile") != null
if (isPlayBuild && !hasUploadKey) {
    throw GradleException("The Play build needs android/key.properties and the upload keystore.")
}


android {
    namespace = "com.alphatech.kaya_app"
    compileSdk = 36
    ndkVersion = flutter.ndkVersion

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17

        /*
            Required by flutter_local_notifications, which the background
            service uses to raise a notification while the app is closed.

            The plugin calls java.time APIs that do not exist on older Android
            versions. Desugaring rewrites them at build time so they work on
            every version this app supports, rather than forcing minSdk up and
            dropping older phones — which matters here, since the cheaper
            handsets this is aimed at are the ones on older Android.
        */
        isCoreLibraryDesugaringEnabled = true
    }

    defaultConfig {
        // TODO: Specify your own unique Application ID (https://developer.android.com/studio/build/application-id.html).
        applicationId = "com.alphatech.kaya_app"
        // You can update the following values to match your application needs.
        // For more information, see: https://flutter.dev/to/review-gradle-config.
        minSdk = flutter.minSdkVersion
        targetSdk = flutter.targetSdkVersion
        versionCode = flutter.versionCode
        versionName = flutter.versionName

        /*
            No Google client id is declared here.

            A manifestPlaceholder named googleClientId used to be set to a
            different client id from the one the app actually signs in with,
            and nothing in AndroidManifest.xml ever referenced it — so it
            configured nothing while looking authoritative, which is worse than
            absent when someone is debugging a sign-in failure.

            google_sign_in needs no client id in the manifest on Android. It
            identifies the app by its package name and signing certificate,
            registered against the Android OAuth client in Google Cloud, and
            takes the *web* client id at runtime as serverClientId so the ID
            token is minted for the backend to verify.
        */
    }

    signingConfigs {
        if (hasUploadKey) {
            create("upload") {
                storeFile = rootProject.file(keystoreProperties.getProperty("storeFile"))
                storePassword = keystoreProperties.getProperty("storePassword")
                keyAlias = keystoreProperties.getProperty("keyAlias")
                keyPassword = keystoreProperties.getProperty("keyPassword")
            }
        }
    }

    buildTypes {
        release {
            signingConfig = signingConfigs.getByName(if (hasUploadKey) "upload" else "debug")
        }
    }

    // The Play bundle drops what Play refuses. Merged over main, release only.
    if (isPlayBuild) {
        sourceSets.getByName("release").manifest.srcFile("src/play/AndroidManifest.xml")
    }
}

kotlin {
    compilerOptions {
        jvmTarget = org.jetbrains.kotlin.gradle.dsl.JvmTarget.JVM_17
    }
}

flutter {
    source = "../.."
}

dependencies {
    // The desugaring library itself, enabled in compileOptions above.
    coreLibraryDesugaring("com.android.tools:desugar_jdk_libs:2.1.4")
}
