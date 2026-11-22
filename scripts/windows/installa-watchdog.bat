@echo off
rem Crea un'attivita' pianificata di Windows che ogni 5 minuti controlla i worker e li riavvia se sono morti.
rem Facoltativo: serve solo se vuoi il riavvio anche a browser chiuso e con tutti i worker fermi.
rem Se XAMPP e' installato altrove, modifica la riga seguente.
set PHP=C:\xampp\php\php.exe
if not exist "%PHP%" (
  echo php.exe non trovato in %PHP%
  echo Apri questo file con il Blocco note e correggi il percorso.
  pause
  exit /b 1
)
set SCRIPT=%~dp0..\watchdog.php
schtasks /create /tn "AI Software House - Watchdog" /sc minute /mo 5 /tr "\"%PHP%\" -f \"%SCRIPT%\"" /f
echo.
echo Fatto. Per toglierlo esegui rimuovi-watchdog.bat
pause
