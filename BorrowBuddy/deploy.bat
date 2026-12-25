@echo off
rem =================================================================
rem  BorrowBuddy - publish this folder to the live website
rem
rem  Uses the settings in config\deploy.ini (see deploy.example.ini):
rem    1. checks every PHP file for syntax errors,
rem    2. packs the project (without local settings and uploaded files),
rem    3. uploads it over SSH and unpacks it on the server,
rem    4. runs scripts/setup.php there: new tables are added,
rem       all live data (items, requests, uploads) is kept.
rem
rem  deploy.bat --quiet   no pause at the end (for automatic use)
rem =================================================================
setlocal EnableExtensions
cd /d "%~dp0"

set "PAUSE_AT_END=1"
if /i "%~1"=="--quiet" set "PAUSE_AT_END="

if not exist "config\deploy.ini" (
    echo config\deploy.ini was not found, so there is no live website to update.
    echo See docs\deployment.md to set one up.
    goto :failed
)
for /f "usebackq eol=; tokens=1,* delims==" %%A in ("config\deploy.ini") do call set "%%A=%%B"
for %%V in (SSH_USER SSH_HOST SSH_KEY REMOTE_DIR SITE_URL) do (
    if not defined %%V (
        echo The setting %%V is missing in config\deploy.ini.
        goto :failed
    )
)

rem Use the tools built into Windows 10/11 (other "tar" programs, e.g. Git's,
rem treat "C:\..." as a network address).
set "TAR=%SystemRoot%\System32\tar.exe"
set "SSH=%SystemRoot%\System32\OpenSSH\ssh.exe"
set "SCP=%SystemRoot%\System32\OpenSSH\scp.exe"
if not exist "%TAR%" (echo The tar command of Windows was not found ^(it is part of Windows 10 and 11^). & goto :failed)
if not exist "%SSH%" (echo The OpenSSH client was not found. Turn on "OpenSSH Client" in Windows Settings ^> Optional features. & goto :failed)

rem --- 1. Syntax check -------------------------------------------------
call :find_php
if defined PHP_EXE (
    echo [1/4] Checking the PHP files for syntax errors...
    set "LINT_FAILED="
    for /r %%F in (*.php) do (
        "%PHP_EXE%" -l "%%F" >nul 2>&1 || (
            "%PHP_EXE%" -l "%%F"
            set "LINT_FAILED=1"
        )
    )
) else (
    echo [1/4] PHP was not found on this computer, so the syntax check is skipped.
)
if defined LINT_FAILED (
    echo Nothing was published. Fix the errors above and run deploy.bat again.
    goto :failed
)

rem --- 2. Pack the project ----------------------------------------------
echo [2/4] Packing the project...
set "ARCHIVE=%TEMP%\borrowbuddy_deploy_%RANDOM%%RANDOM%.tgz"
"%TAR%" -czf "%ARCHIVE%" --format=ustar --exclude=./config/config.php --exclude=./config/deploy.ini ^
    --exclude=./dist --exclude=./.git --exclude=./.claude --exclude=./.vscode --exclude=./.idea ^
    --exclude=*.zip --exclude=*.log --exclude=*.tmp ^
    --exclude=./public/uploads/items/item_* --exclude=./uploads/evidence/evidence_* . || goto :failed

rem --- 3 + 4. Upload, unpack and run the setup on the server ------------
set SSH_OPTIONS=-i "%SSH_KEY%" -o BatchMode=yes -o StrictHostKeyChecking=accept-new
echo [3/4] Uploading to %SSH_HOST%...
"%SCP%" -q %SSH_OPTIONS% "%ARCHIVE%" "%SSH_USER%@%SSH_HOST%:borrowbuddy_deploy.tgz" || goto :upload_failed
echo [4/4] Installing on the server...
"%SSH%" %SSH_OPTIONS% "%SSH_USER%@%SSH_HOST%" "mkdir -p '%REMOTE_DIR%' && tar -xzf borrowbuddy_deploy.tgz -C '%REMOTE_DIR%' --no-same-owner && rm -f borrowbuddy_deploy.tgz && cd '%REMOTE_DIR%' && php scripts/setup.php --quiet" || goto :upload_failed
del "%ARCHIVE%" >nul 2>&1

echo.
echo Done. The live website is up to date: %SITE_URL%
echo.
if defined PAUSE_AT_END pause
exit /b 0

:upload_failed
if defined ARCHIVE del "%ARCHIVE%" >nul 2>&1
echo Publishing failed. Check your internet connection and the settings in config\deploy.ini.
:failed
echo.
if defined PAUSE_AT_END pause
exit /b 1

rem -----------------------------------------------------------------
rem  Looks for php.exe in the usual XAMPP folders, then on the PATH.
rem -----------------------------------------------------------------
:find_php
set "PHP_EXE="
for %%D in (C D E F G H I J) do (
    if not defined PHP_EXE if exist "%%D:\xampp\php\php.exe" set "PHP_EXE=%%D:\xampp\php\php.exe"
)
if not defined PHP_EXE (
    for /f "delims=" %%P in ('where php 2^>nul') do (
        if not defined PHP_EXE set "PHP_EXE=%%P"
    )
)
exit /b 0
