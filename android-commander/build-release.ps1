param(
    [ValidateSet("Release", "Debug")]
    [string]$BuildType = "Release"
)

$ErrorActionPreference = "Stop"
$scriptDir = Split-Path -Parent $MyInvocation.MyCommand.Path
Set-Location $scriptDir

$gradleCmd = if (Test-Path ".\gradlew.bat") { ".\gradlew.bat" } elseif (Get-Command gradle -ErrorAction SilentlyContinue) { "gradle" } else { $null }
if (-not $gradleCmd) {
    Write-Error "Gradle / gradlew.bat not found. Install Gradle or open android-commander/ in Android Studio to generate the wrapper."
    exit 1
}
if (-not $env:ANDROID_HOME -and -not $env:ANDROID_SDK_ROOT) {
    Write-Error "ANDROID_HOME / ANDROID_SDK_ROOT is not set. Install Android SDK (API 35) before building."
    exit 1
}

$task = if ($BuildType -eq "Debug") { "assembleDebug" } else { "assembleRelease" }
& $gradleCmd $task
if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }

$outDir = Join-Path $scriptDir "..\storage\releases"
if (-not (Test-Path $outDir)) { New-Item -ItemType Directory -Path $outDir -Force | Out-Null }
$destApk = Join-Path $outDir "SpectraOps-Commander.apk"

$candidates = @(
    "app\build\outputs\apk\release\app-release.apk",
    "app\build\outputs\apk\release\app-release-unsigned.apk",
    "app\build\outputs\apk\debug\app-debug.apk"
)
$found = $candidates | Where-Object { Test-Path $_ } | Select-Object -First 1
if (-not $found) {
    Write-Error "Build succeeded but APK output not found."
    exit 1
}

Copy-Item -Path $found -Destination $destApk -Force
$hash = (Get-FileHash -Path $destApk -Algorithm SHA256).Hash.ToLower()
Write-Host "[OK] Published $destApk"
Write-Host "SHA-256: $hash"
