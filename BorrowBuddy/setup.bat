@echo off
rem =================================================================
rem  BorrowBuddy - one-click database setup for Windows (XAMPP)
rem
rem  1. Start MySQL in the XAMPP Control Panel.
rem  2. Double-click this file (or run: setup.bat --reset to rebuild
rem     the borrowbuddy database with fresh demo data).
rem =================================================================
setlocal
cd /d "%~dp0"
title BorrowBuddy setup

call :find_php
if not defined PHP_EXE (
    echo PHP was not found.
    echo Install XAMPP ^(https://www.apachefriends.org^) or add php.exe to the PATH, then run this file again.
    echo.
    pause
    exit /b 1
)

echo Using PHP: %PHP_EXE%
echo.
"%PHP_EXE%" scripts\setup.php %*
set "RESULT=%ERRORLEVEL%"
echo.
if "%RESULT%"=="0" (
    echo Setup finished. Double-click start.bat to open BorrowBuddy.
) else (
    echo Setup did not finish. Make sure MySQL is running in the XAMPP Control Panel and try again.
)
echo.
pause
exit /b %RESULT%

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
