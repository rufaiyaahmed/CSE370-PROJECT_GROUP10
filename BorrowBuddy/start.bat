@echo off
rem =================================================================
rem  BorrowBuddy - start the website on http://localhost:8000
rem
rem  MySQL must be running (start it in the XAMPP Control Panel).
rem  A different port can be given: start.bat 8080
rem  Press Ctrl+C in this window to stop the server.
rem =================================================================
setlocal
cd /d "%~dp0"
title BorrowBuddy server

set "PORT=%~1"
if "%PORT%"=="" set "PORT=8000"

call :find_php
if not defined PHP_EXE (
    echo PHP was not found.
    echo Install XAMPP ^(https://www.apachefriends.org^) or add php.exe to the PATH, then run this file again.
    echo.
    pause
    exit /b 1
)

if not exist "config\config.php" (
    echo The database has not been set up yet. Running setup first...
    echo.
    "%PHP_EXE%" scripts\setup.php
    if errorlevel 1 (
        echo.
        echo Setup did not finish. Start MySQL in the XAMPP Control Panel and try again.
        pause
        exit /b 1
    )
    echo.
)

netstat -an | find ":3306" | find "LISTENING" >nul
if errorlevel 1 (
    echo WARNING: MySQL does not seem to be running on port 3306.
    echo Start MySQL in the XAMPP Control Panel, otherwise the pages cannot load their data.
    echo.
)

echo BorrowBuddy is running:
echo   Website      http://localhost:%PORT%/
echo   Admin panel  http://localhost:%PORT%/admin/login.php   (User ID: admin, Password: admin123)
echo.
echo Keep this window open while you use BorrowBuddy. Press Ctrl+C to stop the server.
echo.

rem Open the browser after a short pause, so the server is ready
start "" /b cmd /c "ping -n 3 127.0.0.1 >nul & start "" http://localhost:%PORT%/"

"%PHP_EXE%" -S localhost:%PORT% -t public
exit /b %ERRORLEVEL%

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
