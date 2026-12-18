@echo off
chcp 65001 >nul

REM ----------------------------------------------------------
REM RamsesDB - Spoustec PHP sestaveni
REM ----------------------------------------------------------

echo Spoustim PHP build skript...
php "./BuildRelease.php" BuildRelease.txt sql/--McpDeploy.sql 380000
xcopy /Y Knowledge.txt temp
xcopy /Y F:\Dropbox\RamsesMcp\Mcp_tools.xlsx temp

pause