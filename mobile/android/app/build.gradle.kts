plugins {
    id("com.android.application")
    id("dev.flutter.flutter-gradle-plugin")
}

android {
    namespace = "com.axumatic.rebarcut"
    compileSdk = 36
    ndkVersion = flutter.ndkVersion

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }

    defaultConfig {
        applicationId = "com.axumatic.rebarcut"
        minSdk = 24
        targetSdk = 36
        versionCode = flutter.versionCode
        versionName = flutter.versionName
    }

    val releaseStore = providers.gradleProperty("AXUMATIC_RELEASE_STORE_FILE").orNull
    val releaseStorePassword = providers.gradleProperty("AXUMATIC_RELEASE_STORE_PASSWORD").orNull
    val releaseKeyAlias = providers.gradleProperty("AXUMATIC_RELEASE_KEY_ALIAS").orNull
    val releaseKeyPassword = providers.gradleProperty("AXUMATIC_RELEASE_KEY_PASSWORD").orNull
    if (!releaseStore.isNullOrEmpty()) {
        signingConfigs.create("release") {
            storeFile = file(releaseStore)
            storePassword = releaseStorePassword.orEmpty()
            keyAlias = releaseKeyAlias.orEmpty()
            keyPassword = releaseKeyPassword.orEmpty()
        }
    }

    buildTypes {
        release {
            isMinifyEnabled = true
            isShrinkResources = true
            proguardFiles(
                getDefaultProguardFile("proguard-android-optimize.txt"),
                "proguard-rules.pro",
            )
            // An unsigned release is never represented as Play-ready. Supply
            // the four AXUMATIC_RELEASE_* properties for a signed AAB.
            signingConfigs.findByName("release")?.let { signingConfig = it }
        }
    }

    ndk {
        // Current Play requires 64-bit native code; do not ship a 32-bit ABI.
        abiFilters += "arm64-v8a"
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
