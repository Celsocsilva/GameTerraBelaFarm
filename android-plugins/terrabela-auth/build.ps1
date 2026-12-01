# Compila o plugin Android TerraBelaAuth e copia os AARs para addons/terrabela_auth/bin.
# Usa o Gradle do template Android do Godot (android/build/gradlew), instalado pela primeira exportação com Gradle.
# Requer JDK 17 e Android SDK (os mesmos da exportação do jogo).
$ErrorActionPreference = 'Stop'
$here = Split-Path -Parent $MyInvocation.MyCommand.Path
$gradlew = Join-Path $here '..\..\android\build\gradlew.bat'
if (-not (Test-Path $gradlew)) { throw "Falta android/build: exporte o jogo uma vez com Gradle (use_gradle_build=true)." }
if (-not $env:JAVA_HOME) { $env:JAVA_HOME = 'C:\Program Files\Microsoft\jdk-17.0.21.102-hotspot' }
if (-not $env:ANDROID_HOME) { $env:ANDROID_HOME = Join-Path $env:LOCALAPPDATA 'Android\Sdk' }
& $gradlew -p $here assembleDebug assembleRelease --no-daemon
if ($LASTEXITCODE -ne 0) { throw "Gradle falhou ($LASTEXITCODE)" }
# As saídas do Gradle não podem ficar na pasta do projeto Godot (entram no APK e passam do limite de caminho do Windows).
foreach ($dir in @('plugin\build', 'build', '.gradle')) {
    $full = Join-Path $here $dir
    if (Test-Path $full) { cmd /c "rd /s /q `"\\?\$((Resolve-Path $full).Path)`"" }
}
Get-ChildItem (Join-Path $here '..\..\addons\terrabela_auth\bin') | Format-Table Name, Length
