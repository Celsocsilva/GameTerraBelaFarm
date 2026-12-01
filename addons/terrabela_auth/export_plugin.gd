@tool
extends EditorPlugin
## Liga o plugin Android TerraBelaAuth (login com Google e Facebook) à exportação Android com Gradle.
## O código Kotlin fica em android-plugins/terrabela-auth; a biblioteca compilada (AAR) fica em bin/.
## Recompilar: android-plugins/terrabela-auth/build.ps1
##
## Facebook: App ID e Client Token vêm do Project Settings (terrabela/auth/facebook_app_id e
## facebook_client_token; os dois são públicos por definição da Meta). O App Secret fica só no servidor.

var _export_plugin: AndroidExportPlugin

func _enter_tree() -> void:
    _export_plugin = AndroidExportPlugin.new()
    add_export_plugin(_export_plugin)

func _exit_tree() -> void:
    remove_export_plugin(_export_plugin)
    _export_plugin = null


class AndroidExportPlugin extends EditorExportPlugin:
    const PLUGIN_NAME := "TerraBelaAuth"
    const SETTING_FACEBOOK_APP_ID := "terrabela/auth/facebook_app_id"
    const SETTING_FACEBOOK_CLIENT_TOKEN := "terrabela/auth/facebook_client_token"
    ## Mesmas versões de android-plugins/terrabela-auth/plugin/build.gradle.
    const DEPENDENCIES := [
        "androidx.credentials:credentials:1.3.0",
        "androidx.credentials:credentials-play-services-auth:1.3.0",
        "com.google.android.libraries.identity.googleid:googleid:1.1.1",
        "org.jetbrains.kotlinx:kotlinx-coroutines-android:1.8.1",
        "com.facebook.android:facebook-login:18.0.0",
    ]

    const REMOVED_PERMISSIONS := [
        "com.google.android.gms.permission.AD_ID",
        "android.permission.ACCESS_ADSERVICES_AD_ID",
        "android.permission.ACCESS_ADSERVICES_ATTRIBUTION",
        "android.permission.ACCESS_ADSERVICES_CUSTOM_AUDIENCE",
        "com.google.android.finsky.permission.BIND_GET_INSTALL_REFERRER_SERVICE",
    ]

    func _supports_platform(platform: EditorExportPlatform) -> bool:
        return platform is EditorExportPlatformAndroid

    func _get_android_libraries(_platform: EditorExportPlatform, debug: bool) -> PackedStringArray:
        return PackedStringArray(["terrabela_auth/bin/terrabela-auth-%s.aar" % ("debug" if debug else "release")])

    func _get_android_dependencies(_platform: EditorExportPlatform, _debug: bool) -> PackedStringArray:
        return PackedStringArray(DEPENDENCIES)

    func _get_android_manifest_application_element_contents(_platform: EditorExportPlatform, _debug: bool) -> String:
        return facebook_manifest_entries()

    func _get_android_manifest_element_contents(_platform: EditorExportPlatform, _debug: bool) -> String:
        # O SDK do Facebook declara permissões de publicidade/atribuição; o jogo só usa o login (Data Safety).
        var lines := PackedStringArray()
        for permission in REMOVED_PERMISSIONS:
            lines.append("<uses-permission android:name=\"%s\" tools:node=\"remove\" />" % permission)
        return "\n".join(lines) + "\n"

    func _get_name() -> String:
        return PLUGIN_NAME

    ## Entradas do <application> para o SDK do Facebook. O App ID leva o prefixo "fb" porque o Android
    ## leria um número puro como inteiro, e o SDK só aceita texto.
    static func facebook_manifest_entries() -> String:
        var app_id := String(ProjectSettings.get_setting(SETTING_FACEBOOK_APP_ID, "")).strip_edges()
        var client_token := String(ProjectSettings.get_setting(SETTING_FACEBOOK_CLIENT_TOKEN, "")).strip_edges()
        if app_id == "" or client_token == "":
            push_warning("TerraBelaAuth: Facebook sem App ID/Client Token no Project Settings; login do Facebook fica indisponível.")
            return ""
        var lines := PackedStringArray([
            "<meta-data android:name=\"com.facebook.sdk.ApplicationId\" android:value=\"fb%s\" />" % app_id,
            "<meta-data android:name=\"com.facebook.sdk.ClientToken\" android:value=\"%s\" />" % client_token,
            "<meta-data android:name=\"com.facebook.sdk.AutoLogAppEventsEnabled\" android:value=\"false\" />",
            "<meta-data android:name=\"com.facebook.sdk.AdvertiserIDCollectionEnabled\" android:value=\"false\" />",
        ])
        return "\n".join(lines) + "\n"
