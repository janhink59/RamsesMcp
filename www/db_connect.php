<?php
declare(strict_types=1);

/**
 * RamsesMcp - db_connect.php
 * Verze: 2.3 (18.12.2026)
 *
 * ARCHITEKTONICKÝ KONTEXT (PRO AI):
 * Tento soubor je nízkoúrovňovým základem celého projektu. Zajišťuje veškerou
 * komunikaci s Microsoft SQL Serverem pomocí ovladače sqlsrv. Fyzické připojení
 * se otevírá pod servisním účtem z konfigurace, zatímco logická identita uživatele
 * se spravuje na úrovni databázových relací (SPID) pomocí procedur init_wwwsession,
 * p_get_login_auth a set_login.
 *
 * NÁVAZNOSTI:
 * - PHP knihovna: PasswordAuth.php (stejný soubor jako v Ramses/www/PasswordAuth.php).
 * - Databázové procedury: init_wwwsession, p_get_login_auth, set_login.
 * - Databázové tabulky: ramses_user (pwd, temporary_pwd varchar(255)), invalid_login, wwwsession, dbsession.
 *
 * ZMĚNY:
 * 18.12.2026 - Oprava obejití ověření hesla (heslo se ověřuje vždy před init_wwwsession),
 *              sjednocení IP stopy přes get_client_ip_path() bez přepisování přes X-Forwarded-For,
 *              nastavení mcp_session_id až po úspěšné autentizaci, doplnění JSON_INVALID_UTF8_SUBSTITUTE.
 * 07.12.2026 - Napojení na sdílený modul PasswordAuth.php (PBKDF2-HMAC-SHA256 + zpětná kompatibilita s MD5),
 *              ověření přes p_get_login_auth a atomický rehash přes set_login (@new_pwd),
 *              doplnění sqlsrv_free_stmt() po volání set_login.
 *
 * KLÍČOVÉ PRINCIPY:
 * 1. SINGLETON / SPID: Používáme globální proměnnou GLOBALS['dbconnection']. To je kritické,
 * protože MSSQL session (a identita nastavená přes set_login) je vázána na SPID (vlákno).
 * Pokud bychom vytvořili nové spojení, ztratíme kontext přihlášeného uživatele.
 * 2. DETERMINISTICKÁ RELACE A AUTENTIZACE:
 * a) Fyzická: sqlsrv_connect se připojuje pod servisním účtem (z configu).
 * b) Logická: Generuje se deterministický hash relace (Login + IP stopa + Datum).
 * c) Optimalizace: Po úspěšném ověření hesla se před voláním set_login (který by resetoval
 * stav/cache klienta) volá init_wwwsession. Pokud relace běží, recykluje se stávající stav MSSQL.
 * 3. EXPOZICE STAVU PRO PHP NÁSTROJE: Vygenerované Session ID je dostupné v
 * GLOBALS['mcp_session_id'] pro potřeby PHP nástrojů (sdílená paměť, souborová cache).
 *
 * STRUKTURA GLOBÁLNÍ KONFIGURACE (config):
 * [
 * 'db' => [
 * 'server'  => string, // IP/Host (pevně z rcfg_{SERVER_NAME}.php)
 * 'options' => [
 * 'Database' => string, // Název DB (pevně z rcfg_{SERVER_NAME}.php)
 * 'UID'      => string, // Servisní login
 * 'PWD'      => string  // Servisní heslo
 * ]
 * ],
 * 'mcp' => [
 * 'user'     => string, // Login koncového uživatele (přebíjeno X-Mcp-User)
 * 'password' => string  // Heslo koncového uživatele (přebíjeno X-Mcp-Pass)
 * ]
 * ]
 */

/**
 * getMssqlConnection - Zajišťuje fyzické připojení k SQL Serveru.
 *
 * @global array $config         Musí obsahovat klíče ['db']['server'] a ['db']['options'].
 * @return resource              Vrací aktivní handler sqlsrv spojení.
 * @throws Exception             Rozlišuje chybu chybějící konfigurace a chybu spojení (síť/login).
 */
function getMssqlConnection() {
	global $config;                                                         // Globální konfigurace z index.php

	// 1. Kontrola existence spojení v rámci aktuálního requestu (Singleton)
	if ( isset( $GLOBALS['dbconnection'] ) AND $GLOBALS['dbconnection'] !== false ) { // Recyklace existujícího SPID spojení
		return $GLOBALS['dbconnection'];                                    // Návrat aktivního sqlsrv handleru
	}

	// 2. Validace přítomnosti konfigurace (vytvořeno v index.php)
	if ( !isset( $config['db'] ) ) {                                        // Kontrola existence DB konfigurace
		throw new Exception( "Kritická chyba: Globální konfigurace config['db'] nebyla nalezena. Skript musí běžet přes index.php." );
	}

	if ( !isset( $config['db']['options']['CharacterSet'] ) ) {             // Vynucení UTF-8 komunikace na ovladači sqlsrv
		$config['db']['options']['CharacterSet'] = 'UTF-8';                 // Výchozí kódování pro přenos češtiny
	}

	// 3. Pokus o fyzické připojení
	$conn = sqlsrv_connect( $config['db']['server'], $config['db']['options'] ); // Otevření fyzického spojení na MSSQL

	if ( $conn === false ) {                                                // Ošetření chyby připojení na síťové/DB vrstvě
		$errors = sqlsrv_errors();                                          // Načtení detailů chyby z ODBC/sqlsrv ovladače
		$errJson = json_encode( $errors, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE ); // Bezpečná serializace i při CP1250 chybě ODBC
		throw new Exception( "Chyba fyzického připojení k databázi (sqlsrv_connect): " . (string) $errJson ); // Rozlišení fyzické vrstvy spojení
	}

	// Uložení do globálu pro budoucí volání ve stejném běhu skriptu
	$GLOBALS['dbconnection'] = $conn;                                       // Uložení singleton spojení
	$GLOBALS['dbms'] = 'sqlsrv';                                            // Označení typu DB ovladače pro RamsesLib

	return $conn;                                                           // Vrácení aktivního spojení
}

/**
 * authenticateMcp - Nastavuje identitu koncového uživatele v databázi.
 * Vytváří deterministické Session ID ze síťové stopy a jména. Nejprve vždy ověří
 * heslo přes p_get_login_auth a PasswordAuth.php; teprve poté kontroluje existenci
 * relace pomocí init_wwwsession, aby nedocházelo k opakovanému resetování cache
 * a nastavení uživatele.
 *
 * @param string $user           Login uživatele (Administrator, hink, atd.)
 * @param string $password       Heslo v prostém textu (ověřuje se přes PasswordAuth.php proti PBKDF2 i starému MD5).
 * @param string $ip             Auditní síťová stopa (z get_client_ip_path()).
 * @return string                Vrací vygenerované ID session (pro interní logování).
 * @throws Exception             Vyhazuje chybu, pokud p_get_login_auth nebo set_login selže či vrátí code < 0.
 */
function authenticateMcp( string $user, string $password, string $ip = '' ): string {
	// Získáme singleton spojení (fyzická vrstva)
	$conn = getMssqlConnection();                                           // Získání sdíleného SPID spojení
	$GLOBALS['mcp_session_id'] = null;                                      // Nulování session ID do doby úspěšného ověření

	// 1. Sjednocená síťová stopa (bez přepisování hlavičkou X-Forwarded-For, aby seděla s mcp_join_session_by_ip)
	$realIp = trim( $ip );                                                  // Převzetí předané síťové stopy z volajícího skriptu
	if ( $realIp === '' ) {                                                 // Fallback, pokud volající nepředal IP stopu
		$realIp = function_exists( 'get_client_ip_path' ) ? get_client_ip_path() : ( $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1' ); // Jednotná detekce IP přes RamsesLib
	}

	// 2. Vytvoření deterministického identifikátoru relace (Session ID)
	// Spojením loginu, síťové stopy a aktuálního dne (Y-m-d) zajistíme,
	// že stejný člověk u stejného PC dostane po celý den naprosto stejné ID pro set_login.
	$sep = chr( 124 );                                                      // Oddělovač svislítko pro bezpečný vstup do MD5
	$hashInput = $user . $sep . $realIp . $sep . date( 'Y-m-d' );           // Deterministický základ denní relace
	// Prefix 'mcp_' a zkrácený hash (16 znaků) tvoří ideální řetězec dlouhý 20 znaků,
	// který se bezpečně vejde do standardních DB sloupců pro sessiony.
	$sessionID = 'mcp_' . substr( md5( $hashInput ), 0, 16 );               // Finální 20znakové MCP Session ID

	// 3. VŽDY nejprve načtení uložených hashů a ověření hesla přes sdílený modul PasswordAuth.php
	$sqlAuth = "EXEC p_get_login_auth @login = ?, @client_ip = ?";          // Dotaz na uložené hashe a stav blokace IP adresy
	$stmtAuth = sqlsrv_query( $conn, $sqlAuth, [ $user, $realIp ] );        // Spuštění pomocné autentizační procedury
	if ( $stmtAuth === false ) {                                            // Ošetření chyby SQL nebo chybějící procedury p_get_login_auth
		$errJson = json_encode( sqlsrv_errors(), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE ); // Serializace SQL chyby
		throw new Exception( "Kritická chyba SQL při volání procedury p_get_login_auth: " . (string) $errJson );
	}
	$authRow = sqlsrv_fetch_array( $stmtAuth, SQLSRV_FETCH_ASSOC );         // Načtení řádku s uloženým hashem hesla uživatele
	sqlsrv_free_stmt( $stmtAuth );                                          // Uvolnění výsledku před dalším SQL voláním

	$pwdForSql = '__INVALID_PWD__';                                         // Výchozí neshodná hodnota pro standardní zamítnutí v set_login
	$newPwd = '';                                                           // Nový PBKDF2 hash pro automatickou migraci ze starého MD5
	$passwordVerified = false;                                              // Příznak úspěšného ověření hesla a nezablokovaného přístupu

	if ( is_array( $authRow ) ) {                                           // Účet nalezen nebo je klientská IP adresa dočasně blokována
		if ( (int) $authRow['ip_locked'] === 0 ) {                          // Při blokované IP nezatěžujeme CPU výpočtem PBKDF2
			$storedPwd = (string) ( $authRow['pwd'] ?? '' );                // Uložený primární hash hesla ze sloupce ramses_user.pwd
			$storedTemp = (string) ( $authRow['temporary_pwd'] ?? '' );     // Uložený hash dočasného hesla z ramses_user.temporary_pwd
			$tempValid = ( (int) ( $authRow['temp_pwd_valid'] ?? 0 ) === 1 ); // Kontrola platnosti dočasného hesla (60 minut)
			if ( ramses_verify_password( $password, $storedPwd ) ) {        // Ověření hesla proti primárnímu hashi (PBKDF2 i starý MD5)
				$pwdForSql = $storedPwd;                                    // Předání shodného DB hashe pro kontrolu v set_login
				$passwordVerified = true;                                   // Heslo ověřeno proti primárnímu hashi
				if ( ramses_password_needs_rehash( $storedPwd ) ) {         // Detekce starého MD5 nebo nižšího počtu iterací
					$newPwd = ramses_hash_password( $password );            // Výpočet nového 106znakového PBKDF2 hashe pro migraci
				}
			} elseif ( $tempValid AND ramses_verify_password( $password, $storedTemp ) ) { // Ověření proti platnému dočasnému heslu
				$pwdForSql = $storedTemp;                                   // Předání shodného dočasného hashe do procedury set_login
				$passwordVerified = true;                                   // Heslo ověřeno proti platnému dočasnému heslu
			}
		}
	} else {                                                                // Účet neexistuje nebo nemá povolené přihlášení
		ramses_dummy_verify( $password );                                   // Vyrovnání doby odezvy proti časové enumeraci účtů
	}

	// 4. Recyklace již běžící relace (pouze po úspěšném ověření hesla a bez nutnosti rehashe)
	if ( $passwordVerified AND $newPwd === '' ) {                           // Přeskočit při chybném hesle, blokaci IP nebo probíhající migraci hashe
		$sqlInit = "EXEC init_wwwsession @wwwsession = ?";                  // Dotaz na obnovení existující denní relace
		$stmtInit = sqlsrv_query( $conn, $sqlInit, [ $sessionID ] );        // Pokus o připojení k běžící relaci bez resetu kontextu

		if ( $stmtInit !== false ) {                                        // Zpracování výsledku procedury init_wwwsession
			$initResult = sqlsrv_fetch_array( $stmtInit, SQLSRV_FETCH_ASSOC ); // Načtení návratového kódu inicializace
			sqlsrv_free_stmt( $stmtInit );                                  // Uvolnění kurzoru ihned po přečtení

			// Pokud [code] >= 0, relace již existuje a heslo je ověřené; kontext trvá
			if ( is_array( $initResult ) AND isset( $initResult['code'] ) AND (int) $initResult['code'] >= 0 ) { // Kontrola platnosti existující relace
				$GLOBALS['mcp_session_id'] = $sessionID;                    // Expozice ověřeného Session ID pro PHP nástroje
				return $sessionID;                                          // Návrat bez resetu kontextu uživatele
			}
		}
	}

	// 5. Volání aplikační logiky přihlášení v MSSQL (založení relace, audit zamítnutí a případný atomický rehash přes @new_pwd)
	// Posíláme jednotnou síťovou stopu přímo do procedury jako auditní stopu i klíč pro mcp_join_session_by_ip.
	$sql = "EXEC set_login @wwwsession = ?, @login = ?, @pwd = ?, @client_ip = ?, @application = ?, @new_pwd = ?"; // Parametrizované volání procedury set_login
	$params = [                                                             // Pole vstupních parametrů pro proceduru set_login
		$sessionID,                                                         // Deterministický identifikátor MCP relace
		$user,                                                              // Login koncového uživatele
		$pwdForSql,                                                         // Ověřený DB hash nebo chybový příznak
		$realIp,                                                            // Jednotná klientská IP stopa pro audit, zámek a párování reportů
		'Ramses MCP Server',
		$newPwd                                                             // Nepovinný nový PBKDF2 hash pro atomický rehash
	];

	$stmt = sqlsrv_query( $conn, $sql, $params );                           // Spuštění přihlašovací procedury set_login

	if ( $stmt === false ) {                                                // Ošetření chyby při vykonání SQL příkazu set_login
		$errJson = json_encode( sqlsrv_errors(), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE ); // Serializace SQL chyby
		throw new Exception( "Kritická chyba SQL při volání procedury set_login: " . (string) $errJson );
	}

	// Procedura set_login vrací výsledek (SELECT) s kódem a zprávou
	$authResult = sqlsrv_fetch_array( $stmt, SQLSRV_FETCH_ASSOC );          // Načtení výsledku přihlášení z procedury set_login
	sqlsrv_free_stmt( $stmt );                                              // Uvolnění kurzoru před dalšími dotazy nad stejným SPID

	if ( is_array( $authResult ) AND isset( $authResult['code'] ) AND (int) $authResult['code'] < 0 ) { // Kontrola zamítnutí přihlášení z databáze
		// Logická chyba: špatné heslo, neexistující uživatel, zablokovaný účet.
		$errMsg = (string) ( $authResult['msg'] ?? 'Invalid user login or password' ); // Chybová zpráva vrácená procedurou set_login
		throw new Exception( "Chyba nastavení kontextu uživatele (procedura set_login zamítla přístup): " . $errMsg ); // Vyhození výjimky při zamítnutí přístupu
	}

	$GLOBALS['mcp_session_id'] = $sessionID;                                // Expozice ověřeného Session ID pro PHP nástroje
	return $sessionID;                                                      // Vrácení aktivního Session ID po úspěšném přihlášení
}
