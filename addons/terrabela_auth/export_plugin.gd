@tool
extends EditorPlugin
## Liga o plugin Android TerraBelaAuth (login com Google) à exportação Android com Gradle.
## O código Kotlin fica em android-plugins/terrabela-auth; a biblioteca compilada (AAR) fica em bin/.
## Recompilar: android-plugins/terrabela-auth/build.ps1

var _export_plugin: AndroidExportPlugin

func _enter_tree() -> void:
    _export_plugin = AndroidExportPlugin.new()
    add_export_plugin(_export_plugin)

func _exit_tree() -> void:
    remove_export_plugin(_export_plugin)
    _export_plugin = null


class AndroidExportPlugin extends EditorExportPlugin:
    const PLUGIN_NAME := "TerraBelaAuth"
    const DEPENDENCIES := [
        "androidx.credentials:credentials:1.3.0",
        "androidx.credentials:credentials-play-services-auth:1.3.0",
        "com.google.android.libraries.identity.googleid:googleid:1.1.1",
        "org.jetbrains.kotlinx:kotlinx-coroutines-android:1.8.1",
    ]

    func _supports_platform(platform: EditorExportPlatform) -> bool:
        return platform is EditorExportPlatformAndroid

    func _get_android_libraries(_platform: EditorExportPlatform, debug: bool) -> PackedStringArray:
        return PackedStringArray(["terrabela_auth/bin/terrabela-auth-%s.aar" % ("debug" if debug else "release")])

    func _get_android_dependencies(_platform: EditorExportPlatform, _debug: bool) -> PackedStringArray:
        return PackedStringArray(DEPENDENCIES)

    func _get_name() -> String:
        return PLUGIN_NAME
