@echo off
setlocal
cd /d "%~dp0"

if not exist gradlew.bat (
    echo [ERROR] gradlew.bat not found. Open android-commander in Android Studio to generate the Gradle wrapper or run gradle assembleRelease.
    exit /b 1
)

call gradlew.bat assembleRelease
if errorlevel 1 exit /b 1

if not exist "..\storage\releases" mkdir "..\storage\releases"
copy /Y "app\build\outputs\apk\release\app-release.apk" "..\storage\releases\SpectraOps-Commander.apk" >nul 2>&1
if errorlevel 1 (
    copy /Y "app\build\outputs\apk\release\app-release-unsigned.apk" "..\storage\releases\SpectraOps-Commander.apk"
)
echo [OK] APK copied to storage\releases\SpectraOps-Commander.apk
