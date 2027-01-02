pluginManagement {
    val flutterSdkPath = run {
        val local = file("local.properties")
        val fromFile = if (local.exists()) {
            val properties = java.util.Properties()
            local.inputStream().use { properties.load(it) }
            properties.getProperty("flutter.sdk")
        } else {
            null
        }
        fromFile ?: System.getenv("FLUTTER_SDK")
    }
    require(!flutterSdkPath.isNullOrEmpty()) { "Set flutter.sdk in local.properties or FLUTTER_SDK" }
    includeBuild(file("$flutterSdkPath/packages/flutter_tools/gradle").toPath().toRealPath().toString())

    repositories {
        google()
        mavenCentral()
        gradlePluginPortal()
    }
}

plugins {
    id("dev.flutter.flutter-plugin-loader") version "1.0.0"
    id("com.android.application") version "9.3.1" apply false
    id("org.jetbrains.kotlin.android") version "2.4.20" apply false
}

include(":app")
