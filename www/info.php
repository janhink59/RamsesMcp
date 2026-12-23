<?php
declare(strict_types=1);

/**
 * RamsesMcp - info.php (Diagnostický Dashboard)
 * Verze: 2.7 (23.12.2026)
 *
 * ARCHITEKTONICKÝ KONTEXT (PRO AI):
 * Toto je vizuální diagnostické rozhraní (UI) pro vývojáře. Není součástí
 * standardní JSON-RPC komunikace s AI modely. Vykresluje HTML, nikoliv JSON.
 *
 * ZMĚNY:
 * 23.12.2026 - Zobrazení konfiguračního parametru ollama_url v dashboardu i při chybě připojení,
 *              ošetření prázdné hodnoty ollama_url a překódování systémových chyb stream wrapperu
 *              z Windows-1250 do UTF-8 (/api/version i /api/tags).
 * 22.12.2026 - Doplněna diagnostika provozuschopnosti RAG indexování (model v Ollamě přes /api/tags,
 *              DB objekty a FT index nad dbo.mcp_embedding, správa slovníku www/rag_entity_types.php,
 *              implicitně sbalená sekce synchronizačních procedur a prototypu nové procedury s neutrální
 *              šablonou a detekcí kolize s existující entitou, stav fronty, CLI příkaz a AJAX testy).
 * 18.12.2026 - Sjednoceno získávání IP stopy přes get_client_ip_path() místo REMOTE_ADDR.
 * 16.12.2026 - V generátoru SQL šablon přidáno mapování bigint -> BIGINT a vyřazen
 *              řídicí parametr save_only ze signatury procedury.
 *
 * PŘEDPOKLADY BĚHU:
 * Soubor je volán výhradně skrze index.php (v režimu ?mode=info), který
 * mu připraví globální proměnnou $config a propláchne výstupní buffer.
 *
 * HLAVNÍ CÍLE TOHOTO SOUBORU:
 * 1. Ověřit nízkoúrovňové připojení k databázi (sqlsrv).
 * 2. Ověřit aplikační přihlášení (set_login) pro uživatele definovaného v configu.
 * 3. Vylistovat dostupné MCP nástroje z DB a nabídnout formuláře pro jejich otestování.
 * 4. Ověřit dostupnost vektorizačního serveru (Ollama API).
 * 5. Ověřit provozuschopnost RAG indexování (embedding model, DB struktury, sync procedury, slovník entit a živý test).
 */

header('Content-Type: text/html; charset=utf-8');

/** @global array $config Globální konfigurace připravená v index.php */
global $config;
global $CONFIG_SERVER_NAME;                                                 // Název instance z index.php pro CLI příkaz indexeru

require_once __DIR__ . '/db_interface.php';
require_once __DIR__ . '/db_connect.php'; 

try {
	// Ochrana proti přímému spuštění mimo router
	if (!isset($config)) {
		throw new Exception("Kritická chyba: Globální konfigurace \$config nebyla nalezena. info.php must be called via index.php.");
	}

	$dbi = new db_interface();

	// DESIGN DECISION (Test autentizace):
	// Úmyslně zde izolovaně testujeme metodu authenticate().
	// Využíváme klíče z konfigurace, které už mohly být přepsány hlavičkami z prohlížeče.
	$user = $config['mcp']['user'] ?? '';
	$pass = $config['mcp']['password'] ?? '';
	$ip   = get_client_ip_path();                                           // Sjednocená síťová stopa pro párování relace s reporty

	if (empty($user) || empty($pass)) {
		throw new Exception("V konfiguraci chybí údaje pro MCP autentizaci (user/password).");
	}

	// Pokud set_login selže, vyhodí authenticate() výjimku s popisem chyby z db_connect.php
	$dbi->authenticate($user, $pass, $ip);

	// Načtení dat pro vygenerování tabulky nástrojů
	$data     = $dbi->getToolsForInfo();
	$tools    = $data['tools'];
	$params   = $data['params'];
	$dbStatus = "✅ OK - Připojeno a autentizováno jako '$user'";
	$dbClass  = "ok";
} catch (Throwable $e) {
	$dbStatus = "❌ Chyba: " . $e->getMessage();
	$dbClass  = "error";
	$tools    = [];
	$params   = [];
}

// TEST OLLAMA API (Vektorizační server - VPN Workaround)
$ollamaHasKey = ( isset( $config['mcp'] ) AND is_array( $config['mcp'] ) AND array_key_exists( 'ollama_url', $config['mcp'] ) ); // Kontrola existence klíče ollama_url v konfiguraci
$ollamaUrlRaw = $ollamaHasKey ? trim( (string) ( $config['mcp']['ollama_url'] ?? '' ) ) : ''; // Surová hodnota parametru ollama_url z rcfg souboru
$ollamaUrlIsFallback = ( ! $ollamaHasKey );                                 // Příznak použití výchozí adresy při absenci klíče
$ollamaUrl = $ollamaHasKey ? rtrim( $ollamaUrlRaw, '/' ) : ( 'http://' . 'localhost:11434' ); // Cílová adresa Ollama API bez koncového lomítka
$ollamaUrlDisplay = $ollamaHasKey ? $ollamaUrlRaw : $ollamaUrl;             // Hodnota parametru pro přehled v diagnostice
$ollamaStatus = "❓ Probíhá test...";                                       // Výchozí text stavu Ollama API
$ollamaClass = "";                                                          // Výchozí CSS třída stavu Ollama API

if ( $ollamaUrl === '' ) {                                                  // Ošetření explicitně prázdného parametru ollama_url v konfiguraci
	$ollamaStatus = "❌ Chyba konfigurace - Parametr <code>ollama_url</code> je v konfiguraci prázdný."; // Chybový stav pro prázdnou adresu
	$ollamaClass = "error";                                                 // Červená CSS třída pro konfigurační chybu
} else {
	// Místo cURL použijeme nativní stream wrapper, který lépe snáší VPN adaptéry na Windows
	$context = stream_context_create([
		'http' => [
			'timeout' => 5, // 5 sekund timeout
			'ignore_errors' => true // abychom zachytili i chybové HTTP kódy
		]
	]);

	$apiUrl = $ollamaUrl . '/api/version';                                  // Testovací endpoint pro ověření dostupnosti Ollamy
	$ollamaTargetHtml = '<code>' . htmlspecialchars( $ollamaUrlDisplay, ENT_QUOTES, 'UTF-8' ) . '</code>'; // Bezpečné zobrazení zadané URL v chybě
	if ( $ollamaUrlIsFallback ) {                                           // Označení výchozí hodnoty při chybějícím klíči v rcfg
		$ollamaTargetHtml .= ' (výchozí fallback)';                         // Doplnění informace o použití výchozí adresy
	}

	// Potlačíme nativní warning a odchytíme ho ručně
	error_clear_last();                                                     // Vyčištění předchozího varování PHP před síťovým voláním
	$response = @file_get_contents( $apiUrl, false, $context );             // Odeslání GET požadavku na /api/version

	if ( $response !== false ) {                                            // Zpracování HTTP odpovědi ze serveru Ollama
		// Pokus o parsování HTTP kódu ze systémové proměnné $http_response_header
		$httpCode = 200;                                                    // Výchozí návratový HTTP kód
		if ( isset( $http_response_header ) AND is_array( $http_response_header ) AND isset( $http_response_header[0] ) ) { // Kontrola HTTP stavového řádku
			if ( preg_match( '#HTTP/[0-9\.]+\s+([0-9]+)#', $http_response_header[0], $out ) ) { // Extrakce číselného HTTP kódu
				$httpCode = intval( $out[1] );                              // Převod HTTP kódu na celé číslo
			}
		}

		if ( $httpCode === 200 ) {                                          // Úspěšné připojení k Ollama API
			$apiData = json_decode( $response, true );                      // Dekódování JSON odpovědi s verzí Ollamy
			$ollamaStatus = "✅ OK - Připojeno (Verze: " . htmlspecialchars( (string) ( $apiData['version'] ?? 'neznámá' ), ENT_QUOTES, 'UTF-8' ) . ") [via stream]"; // Zelený stav připojení
			$ollamaClass = "ok";                                            // Zelená CSS třída pro dostupné API
		} else {                                                            // Server odpověděl chybovým HTTP kódem
			$ollamaStatus = "❌ Nedostupné (URL: " . $ollamaTargetHtml . ") - Server odpověděl HTTP " . $httpCode; // Zobrazení URL i HTTP kódu chyby
			$ollamaClass = "error";                                         // Červená CSS třída pro chybu HTTP
		}
	} else {
		// Pokud selže i spojení na síťové vrstvě
		$lastErr = error_get_last();                                        // Načtení systémového chybového hlášení PHP streamu
		$errorMsg = is_array( $lastErr ) ? (string) ( $lastErr['message'] ?? 'Neznámá síťová chyba přes VPN' ) : 'Neznámá síťová chyba přes VPN'; // Text síťové chyby
		if ( ! mb_check_encoding( $errorMsg, 'UTF-8' ) ) {                  // Překódování systémové chyby Windows (CP1250) do UTF-8
			$convertedErr = iconv( 'CP1250', 'UTF-8//IGNORE', $errorMsg );  // Konverze z Windows-1250 do Unicode (UTF-8)
			if ( $convertedErr !== false ) {                                // Ověření úspěšné konverze znakové sady
				$errorMsg = $convertedErr;                                  // Použití překódované UTF-8 zprávy
			}
		}
		// Vyčistíme text chyby od zbytečné omáčky PHP
		$cleanError = (string) preg_replace( '/^file_get_contents\(.*?\): /', '', $errorMsg ); // Odstranění prefixu funkce PHP
		$ollamaStatus = "❌ Nedostupné (URL: " . $ollamaTargetHtml . ") - " . htmlspecialchars( $cleanError, ENT_QUOTES, 'UTF-8' ); // Výpis URL i překódované chyby
		$ollamaClass = "error";                                             // Červená CSS třída pro síťovou chybu
	}
}

// ============================================================================
// DIAGNOSTIKA PROVOZUSCHOPNOSTI RAG INDEXOVÁNÍ A AJAX TESTOVACÍ AKCE
// ============================================================================
$ragModelRaw = trim( (string) ( $config['mcp']['rag_model'] ?? '' ) );      // Explicitní název embedding modelu z konfigurace
$ragModelConfigured = ( $ragModelRaw !== '' );                              // Příznak přítomnosti klíče rag_model v rcfg souboru
$ragModel = $ragModelConfigured ? $ragModelRaw : 'bge-m3';                  // Aktivní embedding model (výchozí shoda s rag_indexer.php)
$ragHostRaw = trim( (string) ( $CONFIG_SERVER_NAME ?? 'localhost' ) );      // Název instance ze vstupního routeru index.php
$ragHostSafe = (string) preg_replace( '/[^a-zA-Z0-9_.-]/', '', $ragHostRaw ); // Sanitizace názvu hosta pro CLI příkaz
if ( $ragHostSafe === '' ) {                                                // Pojistka pro prázdný název hosta
	$ragHostSafe = 'localhost';                                             // Výchozí lokální host pro CLI indexer
}
$ragCliCommand = 'php www/rag_indexer.php --host=' . $ragHostSafe . ' --model=' . $ragModel . ' --batch=16'; // Připravený příkaz pro CLI spuštění indexeru
$ragAction = trim( (string) ( $_GET['rag_action'] ?? '' ) );                // Detekce volitelné AJAX testovací akce pro RAG

// --- AJAX AKCE 1: Živý test vektorizace (/api/embed + round-trip + DB kontrola) ---
if ( $_SERVER['REQUEST_METHOD'] === 'POST' AND $ragAction === 'test_embed' ) { // Spuštění bezstavového testu vektorizace na vyžádání
	if ( $dbClass !== 'ok' ) {                                              // Bezpečnostní pojistka vyžadující úspěšnou DB autentizaci
		echo '<div class="error">Nelze spustit RAG test: DB autentizace na dashboardu selhala.</div>';
		exit;
	}
	if ( $ollamaClass !== 'ok' ) {                                          // Rychlý návrat, pokud už selhal základní test /api/version
		echo '<div class="error">Nelze spustit RAG test: Ollama API není dostupné (' . $ollamaStatus . ').</div>'; // Výpis stavu Ollama API
		exit;
	}

	$ragClientFile = __DIR__ . '/McpRagClient.php';                         // Cesta ke sdílenému RAG klientovi
	if ( ! file_exists( $ragClientFile ) ) {                                // Kontrola existence třídy McpRagClient
		echo '<div class="error">Chybí soubor McpRagClient.php v adresáři www/.</div>';
		exit;
	}

	require_once $ragClientFile;                                            // Načtení třídy McpRagClient pro živý test

	$testText = trim( (string) ( $_POST['test_text'] ?? '' ) );             // Načtení volitelného testovacího textu z formuláře
	if ( $testText === '' ) {                                               // Výchozí česká věta pro ověření diakritiky a sémantiky
		$testText = 'Zálohování databázového serveru a obnova po havárii.'; // Standardní testovací český vstup
	}
	if ( mb_strlen( $testText ) > 1000 ) {                                  // Omezení délky vstupního textu pro rychlý test
		$testText = mb_substr( $testText, 0, 1000 );                        // Bezpečné zkrácení testovacího vstupu
	}

	try {
		$tStart = microtime( true );                                        // Čas zahájení vektorizace přes Ollama API
		$ragClient = new McpRagClient( $ollamaUrl, $ragModel, 60 );         // Inicializace RAG klienta s delším timeoutem pro načtení modelu
		$vec = $ragClient->embedText( $testText, false );                   // Výpočet L2-normalizovaného vektoru dokumentu
		$elapsedMs = (int) round( ( microtime( true ) - $tStart ) * 1000 ); // Celková latence volání /api/embed v milisekundách

		$dims = count( $vec );                                              // Počet dimenzí vráceného vektoru
		$binVec = $ragClient->packVector( $vec );                           // Binární sbalení do 32bit floatů pro VARBINARY
		$binBytes = strlen( $binVec );                                      // Velikost binárního vektoru v bajtech
		$unpackedVec = $ragClient->unpackVector( $binVec );                 // Zpětné rozbalení vektoru pro kontrolu integrity
		$selfDot = $ragClient->dotProduct( $vec, $unpackedVec );            // Skalární součin vektoru se sebou samým (musí být ~1.0)
		$expectedBytes = $dims * 4;                                         // Očekávaná délka pro 32bit float (4 bajty na dimenzi)

		$roundTripOk = ( $dims > 0 AND $binBytes === $expectedBytes AND abs( $selfDot - 1.0 ) < 0.001 ); // Ověření L2 normy a binárního přenosu
		$dbCheckHtml = 'Tabulka dbo.mcp_embedding zatím neexistuje nebo neobsahuje vektory pro model ' . htmlspecialchars( $ragModel, ENT_QUOTES, 'UTF-8' ) . '.'; // Výchozí stav kontroly DB vzorku

		$connTest = getMssqlConnection();                                   // Získání sdíleného DB spojení
		$stmtObjCheck = sqlsrv_query( $connTest, "SELECT OBJECT_ID(N'dbo.mcp_embedding', N'U') AS obj_id" ); // Ověření existence tabulky mcp_embedding
		$hasEmbTable = false;                                               // Příznak přítomnosti tabulky mcp_embedding
		if ( $stmtObjCheck !== false ) {                                    // Zpracování výsledku kontroly objektu
			$objRow = sqlsrv_fetch_array( $stmtObjCheck, SQLSRV_FETCH_ASSOC ); // Načtení ID tabulky
			$hasEmbTable = ( is_array( $objRow ) AND ! empty( $objRow['obj_id'] ) ); // Vyhodnocení existence tabulky
			sqlsrv_free_stmt( $stmtObjCheck );                              // Uvolnění statementu po kontrole
		}

		if ( $hasEmbTable ) {                                               // Kontrola reálného uloženého vektoru z MSSQL
			$sqlSample = implode( "\n", [                                   // Dotaz na poslední uložený vektor aktivního modelu
				"SELECT TOP (1)",
				"	embedding_id,",
				"	dimensions,",
				"	DATALENGTH(embedding) AS bin_len,",
				"	embedding",
				"FROM dbo.mcp_embedding",
				"WHERE model_name = ?",
				"	AND embedding IS NOT NULL",
				"	AND dimensions > 0",
				"ORDER BY embedding_id DESC"
			] );
			$stmtSample = sqlsrv_query( $connTest, $sqlSample, [ $ragModel ] ); // Načtení posledního uloženého vektoru pro aktivní model
			if ( $stmtSample !== false ) {                                  // Zpracování vzorku z databáze
				$sampleRow = sqlsrv_fetch_array( $stmtSample, SQLSRV_FETCH_ASSOC ); // Načtení prvního nalezeného záznamu
				sqlsrv_free_stmt( $stmtSample );                            // Uvolnění kurzoru vzorku

				if ( is_array( $sampleRow ) ) {                             // Porovnání živého vektoru s uloženým řádkem v DB
					$dbEmbId = (int) $sampleRow['embedding_id'];            // ID kontrolovaného záznamu v DB
					$dbDims = (int) $sampleRow['dimensions'];               // Počet dimenzí zapsaný v DB
					$dbBinLen = (int) $sampleRow['bin_len'];                // Skutečná bajtová délka VARBINARY v DB
					$dbUnpacked = $ragClient->unpackVector( (string) ( $sampleRow['embedding'] ?? '' ) ); // Rozbalení binárního vektoru z MSSQL
					$dbSelfDot = $ragClient->dotProduct( $dbUnpacked, $dbUnpacked ); // Ověření L2 normalizace uloženého vektoru
					$simWithTest = ( $dbDims === $dims ) ? $ragClient->dotProduct( $vec, $dbUnpacked ) : 0.0; // Zkušební kosinová podobnost proti DB vzorku

					$dbBinaryOk = ( $dbDims === $dims AND $dbBinLen === ( $dbDims * 4 ) AND abs( $dbSelfDot - 1.0 ) < 0.001 ); // Kontrola integrity uloženého vektoru
					if ( $dbBinaryOk ) {                                    // Všechny kontroly uloženého vektoru prošly
						$dbCheckHtml = '<span class="ok">✅ OK</span> (embedding_id=' . $dbEmbId . ', dimenze=' . $dbDims . ', délka=' . $dbBinLen . ' B, L2 norma=' . number_format( $dbSelfDot, 4, '.', '' ) . ', shoda s testovacím textem=' . number_format( $simWithTest, 4, '.', '' ) . ')'; // Úspěšná kontrola DB vektoru
					} else {                                                // Nesoulad dimenzí nebo poškozená binární data v DB
						$dbCheckHtml = '<span class="error">❌ Nesoulad</span> (embedding_id=' . $dbEmbId . ', DB dimenze=' . $dbDims . ' vs. model=' . $dims . ', délka=' . $dbBinLen . ' B, L2 norma=' . number_format( $dbSelfDot, 4, '.', '' ) . ')'; // Hlášení nekonzistence v DB
					}
				}
			}
		}

		$statusBadge = $roundTripOk ? '<span class="ok">✅ Vektorizace funkční</span>' : '<span class="error">❌ Chyba binárního round-tripu</span>'; // Výsledný stav testu vektorizace
		echo '<div class="status-box">';
		echo '<p><strong>Výsledek testu /api/embed:</strong> ' . $statusBadge . '</p>'; // Výpis hlavního výsledku testu
		echo '<p><strong>Model:</strong> <code>' . htmlspecialchars( $ragModel, ENT_QUOTES, 'UTF-8' ) . '</code> &middot; <strong>Dimenze:</strong> <code>' . $dims . '</code> &middot; <strong>Binární velikost:</strong> <code>' . $binBytes . ' B</code> &middot; <strong>Odezva:</strong> <code>' . $elapsedMs . ' ms</code></p>'; // Technické parametry vráceného vektoru
		echo '<p><strong>L2 normalizace &amp; pack/unpack:</strong> <code>dot(v, v) = ' . number_format( $selfDot, 6, '.', '' ) . '</code></p>'; // Kontrola přesnosti 32bit float serializace
		echo '<p><strong>Kontrola uloženého vektoru v DB:</strong> ' . $dbCheckHtml . '</p>'; // Stav kompatibility s uloženými daty
		echo '</div>';
	} catch ( Throwable $e ) {                                              // Zachycení chyby komunikace s Ollamou či databází
		echo '<div class="error">❌ Test vektorizace selhal: ' . htmlspecialchars( $e->getMessage(), ENT_QUOTES, 'UTF-8' ) . '</div>'; // Bezpečné zobrazení chybové hlášky
	}
	exit;
}

// --- AJAX AKCE 2: Testovací dávka indexeru (zpracuje max. 5 čekajících záznamů v DB) ---
if ( $_SERVER['REQUEST_METHOD'] === 'POST' AND $ragAction === 'index_sample' ) { // Spuštění ověřovací mini-dávky indexování z dashboardu
	if ( $dbClass !== 'ok' ) {                                              // Bezpečnostní pojistka vyžadující úspěšnou DB autentizaci
		echo '<div class="error">Nelze spustit dávku indexeru: DB autentizace na dashboardu selhala.</div>';
		exit;
	}
	if ( $ollamaClass !== 'ok' ) {                                          // Rychlý návrat, pokud už selhal základní test /api/version
		echo '<div class="error">Nelze spustit dávku indexeru: Ollama API není dostupné (' . $ollamaStatus . ').</div>'; // Výpis stavu Ollama API
		exit;
	}

	$ragClientFile = __DIR__ . '/McpRagClient.php';                         // Cesta ke sdílenému RAG klientovi
	if ( ! file_exists( $ragClientFile ) ) {                                // Kontrola existence třídy McpRagClient
		echo '<div class="error">Chybí soubor McpRagClient.php v adresáři www/.</div>';
		exit;
	}

	require_once $ragClientFile;                                            // Načtení RAG klienta pro dávkovou vektorizaci

	try {
		$tStart = microtime( true );                                        // Čas začátku zpracování testovací dávky
		$connIdx = getMssqlConnection();                                    // Získání aktivního DB spojení
		$ragClient = new McpRagClient( $ollamaUrl, $ragModel, 120 );        // Inicializace klienta s delším timeoutem

		$sqlQueue = implode( "\n", [                                        // Výběr nejvýše 5 čekajících řádků k testovací indexaci
			"SELECT TOP (5)",
			"	embedding_id,",
			"	entity_type,",
			"	entity_key,",
			"	heading,",
			"	content",
			"FROM dbo.mcp_embedding",
			"WHERE model_name = ?",
			"	AND embedding IS NULL",
			"ORDER BY embedding_id ASC"
		] );
		$stmtQueue = sqlsrv_query( $connIdx, $sqlQueue, [ $ragModel ] );    // Načtení až 5 čekajících řádků z fronty
		if ( $stmtQueue === false ) {                                       // Ošetření chyby čtení tabulky mcp_embedding
			$errJson = json_encode( sqlsrv_errors(), JSON_UNESCAPED_UNICODE + JSON_INVALID_UTF8_SUBSTITUTE ); // Serializace chybového hlášení SQL
			throw new Exception( 'Chyba při čtení fronty dbo.mcp_embedding: ' . (string) $errJson ); // Vyhození výjimky s detailem
		}

		$batchRows = [];                                                    // Metadata vybraných řádků k indexaci
		$batchTexts = [];                                                   // Skládané texty pro dávkové volání Ollamy
		while ( $qRow = sqlsrv_fetch_array( $stmtQueue, SQLSRV_FETCH_ASSOC ) ) { // Průchod čekajícími záznamy
			$heading = trim( (string) ( $qRow['heading'] ?? '' ) );         // Nadpis záznamu nebo sekce
			$content = trim( (string) ( $qRow['content'] ?? '' ) );         // Samotný obsah k vektorizaci
			$combined = ( $heading !== '' ) ? ( $heading . "\n" . $content ) : $content; // Shodný formát textu jako v rag_indexer.php
			$batchRows[] = [                                                // Uložení metadat řádku pro zápis a report
				'embedding_id' => (int) $qRow['embedding_id'],              // Primární klíč chunku
				'entity_type'  => (string) ( $qRow['entity_type'] ?? '' ),  // Kód typu indexované entity
				'entity_key'   => (string) ( $qRow['entity_key'] ?? '' )    // Identifikátor entity
			];
			$batchTexts[] = $combined;                                      // Přidání textu do dávky pro /api/embed
		}
		sqlsrv_free_stmt( $stmtQueue );                                     // Uvolnění kurzoru fronty

		if ( count( $batchRows ) === 0 ) {                                  // Fronta pro aktivní model neobsahuje čekající řádky
			echo '<div class="status-box"><p><span class="ok">✅ Fronta je prázdná</span> — pro model <code>' . htmlspecialchars( $ragModel, ENT_QUOTES, 'UTF-8' ) . '</code> nečeká žádný řádek s <code>embedding IS NULL</code>.</p></div>'; // Informace o prázdné frontě
			exit;
		}

		$vectors = $ragClient->embedBatch( $batchTexts, false );            // Výpočet normalizovaných vektorů přes Ollama API

		if ( sqlsrv_begin_transaction( $connIdx ) === false ) {             // Zahájení transakce pro atomický zápis dávky
			throw new Exception( 'Nepodařilo se zahájit databázovou transakci.' );
		}

		$sqlUpdate = implode( "\n", [                                       // Příkaz pro zápis spočítaného binárního vektoru
			"UPDATE dbo.mcp_embedding",
			"SET",
			"	dimensions = ?,",
			"	embedding  = ?,",
			"	updated_at = SYSDATETIME()",
			"WHERE embedding_id = ?"
		] );

		$indexedLabels = [];                                                // Popisky zpracovaných řádků pro přehled
		$savedDims = 0;                                                     // Počet dimenzí zapsaného vektoru
		foreach ( $batchRows as $idx => $meta ) {                           // Zápis binárních vektorů zpět do MSSQL
			$vec = $vectors[$idx];                                          // Normalizovaný vektor pro aktuální řádek
			$savedDims = count( $vec );                                     // Počet dimenzí aktuálního vektoru
			$binData = $ragClient->packVector( $vec );                      // Binární převod na 32bit floaty

			$updateParams = [                                               // Explicitní binární binding pro sqlsrv + UTF-8
				$savedDims,                                                 // Počet dimenzí (SMALLINT)
				[
					$binData,                                               // Surová binární data float vektoru
					SQLSRV_PARAM_IN,
					SQLSRV_PHPTYPE_STRING( SQLSRV_ENC_BINARY ),
					SQLSRV_SQLTYPE_VARBINARY( 'max' )
				],
				$meta['embedding_id']                                       // Primární klíč aktualizovaného řádků
			];

			$stmtUpd = sqlsrv_query( $connIdx, $sqlUpdate, $updateParams ); // Zápis vektoru do dbo.mcp_embedding
			if ( $stmtUpd === false ) {                                     // Rollback celé dávky při chybě zápisu
				$updErrors = sqlsrv_errors();                               // Zachycení detailu SQL chyby před rollbackem
				sqlsrv_rollback( $connIdx );                                // Vrácení neúplné transakce
				$errJson = json_encode( $updErrors, JSON_UNESCAPED_UNICODE + JSON_INVALID_UTF8_SUBSTITUTE ); // Serializace chybového hlášení zápisu
				throw new Exception( 'Chyba při zápisu embedding_id=' . $meta['embedding_id'] . ': ' . (string) $errJson ); // Hlášení selhání zápisu
			}
			sqlsrv_free_stmt( $stmtUpd );                                   // Uvolnění statementu po UPDATE
			$indexedLabels[] = '#' . $meta['embedding_id'] . ' (' . $meta['entity_type'] . ':' . $meta['entity_key'] . ')'; // Záznam do souhrnu
		}

		if ( sqlsrv_commit( $connIdx ) === false ) {                        // Potvrzení transakce po zápisu všech řádků
			sqlsrv_rollback( $connIdx );                                    // Pojistný rollback při selhání commitu
			throw new Exception( 'Nepodařilo se potvrdit databázovou transakci.' );
		}

		$remainingCount = 0;                                                // Počet zbývajících neindexovaných řádků ve frontě
		$stmtRem = sqlsrv_query( $connIdx, "SELECT COUNT(*) AS cnt FROM dbo.mcp_embedding WHERE model_name = ? AND embedding IS NULL", [ $ragModel ] ); // Dotaz na počet zbývajících záznamů ve frontě
		if ( $stmtRem !== false ) {                                         // Načtení zbývajícího počtu záznamů
			$remRow = sqlsrv_fetch_array( $stmtRem, SQLSRV_FETCH_ASSOC );   // Přečtení agregačního řádku
			if ( is_array( $remRow ) ) {                                    // Ověření existence výsledku
				$remainingCount = (int) ( $remRow['cnt'] ?? 0 );            // Převod počtu na celé číslo
			}
			sqlsrv_free_stmt( $stmtRem );                                   // Uvolnění kurzoru zůstatku
		}

		$elapsedMs = (int) round( ( microtime( true ) - $tStart ) * 1000 ); // Celková doba zpracování dávky v ms
		echo '<div class="status-box">';
		echo '<p><span class="ok">✅ Testovací dávka úspěšně zaindexována</span> — zpracováno <strong>' . count( $batchRows ) . '</strong> záznamů za <code>' . $elapsedMs . ' ms</code> (dimenze: <code>' . $savedDims . '</code>).</p>'; // Souhrn zpracované dávky
		echo '<p><strong>Zapsané záznamy:</strong> <code>' . htmlspecialchars( implode( ', ', $indexedLabels ), ENT_QUOTES, 'UTF-8' ) . '</code></p>'; // Přehled zapsaných ID
		echo '<p><strong>Zbývá ve frontě pro model ' . htmlspecialchars( $ragModel, ENT_QUOTES, 'UTF-8' ) . ':</strong> <code>' . $remainingCount . '</code> (pro aktualizaci tabulky výše obnovte stránku).</p>'; // Informace o zbývající frontě
		echo '</div>';
	} catch ( Throwable $e ) {                                              // Zachycení chyby během testovacího indexování
		echo '<div class="error">❌ Testovací dávka selhala: ' . htmlspecialchars( $e->getMessage(), ENT_QUOTES, 'UTF-8' ) . '</div>'; // Výpis chyby do dashboardu
	}
	exit;
}

// --- PASIVNÍ DIAGNOSTIKA RAG PŘI NAČTENÍ STRÁNKY mode=info ---
$ragChecks = [];                                                            // Seznam kontrolních řádků pro kartu RAG diagnostiky
$ragStatsRows = [];                                                         // Agregovaný přehled tabulky dbo.mcp_embedding
$ragSyncProcs = [];                                                         // Seznam existujících synchronizačních procedur z sys.procedures
$ragExistingSyncEntities = [];                                              // Seznam entit, které už mají vlastní sync proceduru v DB
$ragEntityCounts = [];                                                      // Počty záznamů v dbo.mcp_embedding podle entity_type
$ragDbDiscoveredEntities = [];                                              // Všechny typy entit zjištěné v aktuální DB (procedury i tabulka)
$ragHasTable = false;                                                       // Příznak existence tabulky dbo.mcp_embedding
$ragActivePending = 0;                                                      // Počet čekajících záznamů pro aktivní rag_model
$ragActiveIndexed = 0;                                                      // Počet zaindexovaných záznamů pro aktivní rag_model
$ragHasCriticalError = false;                                               // Příznak kritické závady bránící indexování
$ragHasWarning = false;                                                     // Příznak varování (funkční s výhradou)

// 1. Kontrola konfigurace embedding modelu v rcfg_*.php
$ragModelLower = strtolower( $ragModel );                                   // Normalizace názvu modelu pro heuristiku
if ( ! $ragModelConfigured ) {                                              // Klíč rag_model chybí v konfiguračním souboru
	$ragHasWarning = true;                                                  // Označení konfiguračního upozornění
	$ragChecks[] = [                                                        // Zápis stavu konfigurace modelu
		'name'   => 'Konfigurace rag_model',
		'class'  => 'warn',
		'status' => '⚠️ Použit výchozí fallback (' . $ragModel . ')',       // Stav použití výchozího modelu
		'detail' => "V rcfg_{$ragHostSafe}.php není klíč config['mcp']['rag_model'] nastaven — používá se výchozí '{$ragModel}'." // Popis chybějící konfigurace
	];
} elseif ( str_starts_with( $ragModelLower, 'mxbai-embed-large' ) ) {       // Upozornění na anglický model s oknem 512 tokenů
	$ragHasWarning = true;                                                  // Označení jazykového omezení modelu
	$ragChecks[] = [                                                        // Zápis varování pro mxbai-embed-large
		'name'   => 'Konfigurace rag_model',
		'class'  => 'warn',
		'status' => '⚠️ Technický testovací model (' . $ragModel . ')',     // Stav omezení testovacího modelu
		'detail' => 'Model mxbai-embed-large je primárně anglický (512 tokenů). Pro češtinu přepněte na bge-m3 nebo qwen3-embedding:0.6b.'
	];
} else {                                                                    // Explicitně nakonfigurovaný model
	$ragChecks[] = [                                                        // Zápis platné konfigurace modelu
		'name'   => 'Konfigurace rag_model',
		'class'  => 'ok',
		'status' => '✅ OK (' . $ragModel . ')',                            // Stav potvrzené konfigurace modelu
		'detail' => "Klíč config['mcp']['rag_model'] je explicitně nastaven."
	];
}

// 2. Ověření dostupnosti embedding modelu na serveru Ollama (/api/tags)
if ( $ollamaClass === 'ok' ) {                                              // Dotaz na /api/tags voláme jen při dostupném Ollama API
	$tagsContext = stream_context_create( [                                 // Stejný VPN-safe stream wrapper jako u /api/version
		'http' => [
			'timeout'       => 5,
			'ignore_errors' => true
		]
	] );
	$tagsUrl = $ollamaUrl . '/api/tags';                                    // Endpoint se seznamem lokálně stažených modelů
	error_clear_last();                                                     // Vyčištění předchozího varování PHP před voláním /api/tags
	$tagsResp = @file_get_contents( $tagsUrl, false, $tagsContext );        // Načtení seznamu modelů z Ollamy
	if ( $tagsResp !== false ) {                                            // Zpracování JSON odpovědi z /api/tags
		$tagsData = json_decode( $tagsResp, true );                         // Dekódování seznamu modelů
		$installedModels = [];                                              // Názvy všech dostupných modelů v Ollamě
		$matchedModelInfo = null;                                           // Nalezený detail pro aktivní rag_model
		$hasTagColon = str_contains( $ragModel, ':' );                      // Kontrola explicitního tagu u názvu modelu

		if ( is_array( $tagsData ) AND isset( $tagsData['models'] ) AND is_array( $tagsData['models'] ) ) { // Průchod vrácenými modely
			foreach ( $tagsData['models'] as $mItem ) {                     // Porovnání jednotlivých modelů v Ollamě
				$mName = (string) ( $mItem['name'] ?? '' );                 // Plný název modelu včetně tagu
				if ( $mName === '' ) {                                      // Přeskočení neúplné položky
					continue;
				}
				$installedModels[] = $mName;                                // Přidání modelu do seznamu nainstalovaných
				$isExactMatch = ( strcasecmp( $mName, $ragModel ) === 0 );  // Přesná shoda názvu modelu
				$isLatestMatch = ( ! $hasTagColon AND strcasecmp( $mName, $ragModel . ':latest' ) === 0 ); // Shoda s implicitním tagem :latest
				if ( $isExactMatch OR $isLatestMatch ) {                    // Aktivní embedding model je v Ollamě k dispozici
					$matchedModelInfo = $mItem;                             // Uchování metadat nalezeného modelu
				}
			}
		}

		if ( $matchedModelInfo !== null ) {                                 // Nakonfigurovaný model je připraven v Ollamě
			$sizeBytes = (int) ( $matchedModelInfo['size'] ?? 0 );          // Velikost staženého modelu v bajtech
			$sizeMb = ( $sizeBytes > 0 ) ? ( number_format( $sizeBytes / 1048576, 0, '.', ' ' ) . ' MB' ) : 'neznámá velikost'; // Převod velikosti na MB
			$ragChecks[] = [                                                // Zápis úspěšné dostupnosti modelu
				'name'   => 'Model v Ollamě (/api/tags)',
				'class'  => 'ok',
				'status' => '✅ Nainstalován (' . (string) $matchedModelInfo['name'] . ')', // Nalezený model v Ollamě
				'detail' => 'Velikost modelu: ' . $sizeMb . '. Celkem modelů v Ollamě: ' . count( $installedModels ) . '.' // Podrobnosti o velikosti a počtu modelů
			];
		} else {                                                            // Požadovaný embedding model v Ollamě chybí
			$ragHasCriticalError = true;                                    // Bez modelu v Ollamě nemůže indexování běžet
			$availStr = ( count( $installedModels ) > 0 ) ? implode( ', ', $installedModels ) : 'žádné modely'; // Přehled aktuálních modelů
			$ragChecks[] = [                                                // Zápis chybějícího modelu
				'name'   => 'Model v Ollamě (/api/tags)',
				'class'  => 'error',
				'status' => '❌ Model chybí (' . $ragModel . ')',           // Hlášení chybějícího modelu
				'detail' => 'Spusťte na Ollama serveru: ollama pull ' . $ragModel . ' — Dostupné modely: ' . $availStr // Návod ke stažení modelu
			];
		}
	} else {                                                                // Selhalo načtení seznamu modelů
		$ragHasCriticalError = true;                                        // Nelze ověřit přítomnost modelu
		$tagsErrLast = error_get_last();                                    // Načtení detailu chyby při čtení /api/tags
		$tagsErrMsg = is_array( $tagsErrLast ) ? (string) ( $tagsErrLast['message'] ?? '' ) : ''; // Surový text chyby streamu
		if ( $tagsErrMsg !== '' AND ! mb_check_encoding( $tagsErrMsg, 'UTF-8' ) ) { // Překódování chyby Windows (CP1250) do UTF-8
			$tagsErrConv = iconv( 'CP1250', 'UTF-8//IGNORE', $tagsErrMsg ); // Konverze hlášení z kódování Windows-1250
			if ( $tagsErrConv !== false ) {                                 // Ověření úspěšné konverze znakové sady
				$tagsErrMsg = $tagsErrConv;                                 // Použití překódované UTF-8 zprávy
			}
		}
		$tagsErrClean = ( $tagsErrMsg !== '' ) ? ( ' (' . (string) preg_replace( '/^file_get_contents\(.*?\): /', '', $tagsErrMsg ) . ')' ) : ''; // Očištěný detail chyby
		$ragChecks[] = [                                                    // Zápis chyby endpointu /api/tags
			'name'   => 'Model v Ollamě (/api/tags)',
			'class'  => 'error',
			'status' => '❌ Nelze načíst /api/tags',
			'detail' => 'Endpoint /api/version odpověděl, ale ' . $tagsUrl . ' selhal' . $tagsErrClean . '.' // Detail s URL a příčinou chyby
		];
	}
} else {                                                                    // Ollama API je nedostupné
	$ragHasCriticalError = true;                                            // Bez Ollamy nemůže indexování běžet
	$ragOllamaDetail = ( $ollamaUrl !== '' ) ? ( 'Nejprve zprovozněte spojení na ' . $ollamaUrl . '.' ) : "Nejprve nastavte platnou adresu v config['mcp']['ollama_url']."; // Upřesnění postupu při nedostupné Ollamě
	$ragChecks[] = [                                                        // Zápis přeskočené kontroly /api/tags
		'name'   => 'Model v Ollamě (/api/tags)',
		'class'  => 'error',
		'status' => '❌ Ollama nedostupná',
		'detail' => $ragOllamaDetail                                        // Odkaz na cílovou adresu Ollamy nebo chybějící konfiguraci
	];
}

// 3. Kontrola PHP komponent RAG na serveru a registrace nástroje search_rag
$ragFiles = [                                                               // Povinné PHP soubory pro RAG indexování a hledání
	'McpRagClient.php'          => __DIR__ . '/McpRagClient.php',           // Sdílený klient pro Ollama API a RRF
	'rag_indexer.php'           => __DIR__ . '/rag_indexer.php',            // CLI dávkový indexer fronty
	'tools/mcp_tool_search_rag' => __DIR__ . '/tools/mcp_tool_search_rag.php' // Negenerický MCP nástroj pro hybridní hledání
];
$missingRagFiles = [];                                                      // Seznam chybějících PHP souborů na disku
foreach ( $ragFiles as $label => $path ) {                                  // Ověření existence jednotlivých souborů
	if ( ! file_exists( $path ) ) {                                         // Chybějící soubor zaznamenáme
		$missingRagFiles[] = $label;                                        // Přidání názvu chybějícího souboru
	}
}
$searchRagRegistered = isset( $tools['search_rag'] );                       // Ověření registrace nástroje search_rag v mcp_tool

if ( count( $missingRagFiles ) > 0 ) {                                      // Chybí některá ze základních PHP tříd RAG
	$ragHasCriticalError = true;                                            // Indexování nebo vyhledávání nemůže fungovat
	$ragChecks[] = [                                                        // Zápis chyby chybějících souborů
		'name'   => 'PHP soubory & nástroj search_rag',
		'class'  => 'error',
		'status' => '❌ Chybí soubory',
		'detail' => 'Chybějící soubory: ' . implode( ', ', $missingRagFiles ) . '.' // Výpis chybějících PHP souborů
	];
} elseif ( ! $searchRagRegistered ) {                                       // Soubory jsou na disku, ale search_rag chybí v mcp_tool
	$ragHasWarning = true;                                                  // Indexování může běžet, ale AI nástroj ještě nevidí
	$ragChecks[] = [                                                        // Zápis varování o neregistrovaném nástroji
		'name'   => 'PHP soubory & nástroj search_rag',
		'class'  => 'warn',
		'status' => '⚠️ Soubory OK, nástroj search_rag neregistrován',
		'detail' => 'McpRagClient.php, rag_indexer.php i mcp_tool_search_rag.php existují, ale search_rag (is_generic = 0) zatím není v tabulce mcp_tool.'
	];
} else {                                                                    // Všechny soubory i registrace nástroje jsou připraveny
	$ragChecks[] = [                                                        // Zápis plné připravenosti PHP vrstvy
		'name'   => 'PHP soubory & nástroj search_rag',
		'class'  => 'ok',
		'status' => '✅ OK',
		'detail' => 'McpRagClient.php, rag_indexer.php, tools/mcp_tool_search_rag.php i registrace search_rag v mcp_tool jsou v pořádku.'
	];
}

// 4. Kontrola databázových objektů RAG, synchronizačních procedur a stavu fronty
if ( $dbClass === 'ok' ) {                                                  // Databázové kontroly běží jen po úspěšné DB autentizaci
	$connRag = getMssqlConnection();                                        // Získání singleton spojení z db_connect.php

	$sqlRagMeta = implode( "\n", [                                          // Dotaz na systémová metadata RAG objektů v MSSQL 2019
		"SELECT",
		"	OBJECT_ID(N'dbo.mcp_embedding', N'U')                                       AS emb_table_id,",
		"	OBJECT_ID(N'dbo.p_mcp_rag_search_candidates', N'P')                         AS cand_proc_id,",
		"	OBJECT_DEFINITION(OBJECT_ID(N'dbo.p_mcp_rag_search_candidates', N'P'))      AS cand_proc_def,",
		"	CAST(SERVERPROPERTY('IsFullTextInstalled') AS INT)                          AS ft_installed,",
		"	CAST(OBJECTPROPERTYEX(OBJECT_ID(N'dbo.mcp_embedding', N'U'), 'TableFulltextPopulateStatus') AS INT) AS ft_pop_status,",
		"	fi.is_enabled                                                               AS ft_enabled,",
		"	fi.change_tracking_state_desc                                               AS ft_tracking",
		"FROM (SELECT 1 AS dummy) AS d",
		"LEFT OUTER JOIN sys.fulltext_indexes AS fi",
		"	ON fi.[object_id] = OBJECT_ID(N'dbo.mcp_embedding', N'U')"
	] );
	$stmtRagMeta = sqlsrv_query( $connRag, $sqlRagMeta );                   // Dotaz na systémová metadata RAG objektů v MSSQL 2019
	$ragMeta = null;                                                        // Výsledek dotazu na DB metadata
	if ( $stmtRagMeta !== false ) {                                         // Načtení řádku s metadaty objektů
		$ragMeta = sqlsrv_fetch_array( $stmtRagMeta, SQLSRV_FETCH_ASSOC );  // Přečtení asociativního pole metadat
		sqlsrv_free_stmt( $stmtRagMeta );                                   // Uvolnění statementu metadat
	}

	if ( is_array( $ragMeta ) ) {                                           // Vyhodnocení existence tabulky, FT indexu a procedury
		$ragHasTable = ! empty( $ragMeta['emb_table_id'] );                 // Ověření přítomnosti tabulky dbo.mcp_embedding
		$hasCandProc = ! empty( $ragMeta['cand_proc_id'] );                 // Ověření přítomnosti bezpečnostní procedury
		$candProcDef = (string) ( $ragMeta['cand_proc_def'] ?? '' );        // Zdrojový kód procedury p_mcp_rag_search_candidates
		$ftInstalled = ( (int) ( $ragMeta['ft_installed'] ?? 0 ) === 1 );   // Ověření instalace Full-Text komponenty MSSQL
		$ftEnabled = ( isset( $ragMeta['ft_enabled'] ) AND (int) $ragMeta['ft_enabled'] === 1 ); // Ověření aktivního FT indexu na mcp_embedding
		$ftTracking = (string) ( $ragMeta['ft_tracking'] ?? '' );           // Stav sledování změn FT indexu (AUTO / MANUAL / OFF)
		$ftPopCode = isset( $ragMeta['ft_pop_status'] ) ? (int) $ragMeta['ft_pop_status'] : -1; // Kód stavu populace FT indexu

		// 4a. Tabulka dbo.mcp_embedding
		if ( $ragHasTable ) {                                               // Tabulka vektorů již v databázi existuje
			$ragChecks[] = [                                                // Zápis OK pro tabulku mcp_embedding
				'name'   => 'DB tabulka dbo.mcp_embedding',
				'class'  => 'ok',
				'status' => '✅ Existuje',
				'detail' => 'Perzistentní tabulka pro texty, content_hash a binární vektory VARBINARY(MAX) je nasazena.'
			];
		} else {                                                            // Tabulka mcp_embedding chybí v databázi
			$ragHasCriticalError = true;                                    // Bez tabulky nelze spouštět indexer
			$ragChecks[] = [                                                // Zápis chyby chybějící tabulky
				'name'   => 'DB tabulka dbo.mcp_embedding',
				'class'  => 'error',
				'status' => '❌ Chybí v databázi',
				'detail' => 'Nasaďte skript sql/create_table_mcp_embedding.sql (v sql/--McpDeploy.sql zatím chybí).'
			];
		}

		// 4b. Full-Text index na dbo.mcp_embedding
		if ( ! $ftInstalled ) {                                             // Na SQL Serveru není nainstalována Full-Text služba
			$ragHasCriticalError = true;                                    // Hybridní RRF vyžaduje FREETEXTTABLE
			$ragChecks[] = [                                                // Zápis chyby chybějícího Full-Textu
				'name'   => 'Full-Text index (dbo.mcp_embedding)',
				'class'  => 'error',
				'status' => '❌ Full-Text není nainstalován',
				'detail' => 'SQL Server hlásí IsFullTextInstalled = 0.'
			];
		} elseif ( ! $ragHasTable ) {                                       // Bez tabulky nelze ověřit její FT index
			$ragChecks[] = [                                                // Zápis navázané chyby na chybějící tabulku
				'name'   => 'Full-Text index (dbo.mcp_embedding)',
				'class'  => 'error',
				'status' => '❌ Chybí (tabulka neexistuje)',
				'detail' => 'Po vytvoření tabulky dbo.mcp_embedding založte FT index přes p_create_fulltext_index.'
			];
		} elseif ( $ftEnabled ) {                                           // Full-Text index na tabulce je aktivní
			$popLabels = [                                                  // Překlad stavových kódů TableFulltextPopulateStatus
				0 => 'Idle (aktualizováno)',
				1 => 'Probíhá plná populace',
				2 => 'Pozastaveno',
				3 => 'Omezeno (throttled)',
				4 => 'Obnova (recovering)',
				5 => 'Vypnuto (shutdown)',
				6 => 'Probíhá přírůstková populace',
				7 => 'Sestavování indexu',
				8 => 'Pozastaveno (plný disk)',
				9 => 'Change tracking aktivní'
			];
			$popText = $popLabels[$ftPopCode] ?? ( 'Stav ' . $ftPopCode );  // Lidsky čitelný popis stavu populace
			$ragChecks[] = [                                                // Zápis OK pro Full-Text index
				'name'   => 'Full-Text index (dbo.mcp_embedding)',
				'class'  => 'ok',
				'status' => '✅ Aktivní (' . $ftTracking . ')',             // Stav aktivního sledování změn FT indexu
				'detail' => 'Populace indexu: ' . $popText . '.'            // Popis aktuálního stavu populace FT indexu
			];
		} else {                                                            // Tabulka existuje, ale chybí na ní Full-Text index
			$ragHasCriticalError = true;                                    // Bez FT indexu selže FREETEXTTABLE v p_mcp_rag_search_candidates
			$ragChecks[] = [                                                // Zápis chybějícího FT indexu
				'name'   => 'Full-Text index (dbo.mcp_embedding)',
				'class'  => 'error',
				'status' => '❌ Chybí nebo je vypnutý',
				'detail' => 'Chybí aktivní FT index nad (heading, content) — procedura p_mcp_rag_search_candidates by selhala.'
			];
		}

		// 4c. Procedura dbo.p_mcp_rag_search_candidates
		if ( $hasCandProc ) {                                               // Bezpečnostní procedura existuje
			$ragChecks[] = [                                                // Zápis OK pro bezpečnostní proceduru
				'name'   => 'DB procedura p_mcp_rag_search_candidates',
				'class'  => 'ok',
				'status' => '✅ Existuje',
				'detail' => 'Bezpečnostní SP brána pro filtrování oprávnění pod @@SPID je nasazena.'
			];
		} else {                                                            // Chybí procedura pro vyhledávání kandidátů
			$ragHasWarning = true;                                          // Indexování samo o sobě může běžet, ale search_rag ne
			$ragChecks[] = [                                                // Zápis chybějící procedury
				'name'   => 'DB procedura p_mcp_rag_search_candidates',
				'class'  => 'error',
				'status' => '❌ Chybí v databázi',
				'detail' => 'Nasaďte skript sql/p_mcp_rag_search_candidates.sql.'
			];
		}

		// 4d. Agregovaná statistika fronty a zaindexovaných vektorů v dbo.mcp_embedding
		if ( $ragHasTable ) {                                               // Načtení rozpadu záznamů podle modelu a entity
			$sqlRagStats = implode( "\n", [                                 // Agregovaný přehled stavů v tabulce mcp_embedding
				"SELECT",
				"	model_name,",
				"	entity_type,",
				"	COUNT(*)                                                                 AS total_rows,",
				"	SUM(CASE WHEN embedding IS NOT NULL AND dimensions > 0 THEN 1 ELSE 0 END) AS indexed_rows,",
				"	SUM(CASE WHEN embedding IS NULL THEN 1 ELSE 0 END)                       AS pending_rows,",
				"	MIN(CASE WHEN embedding IS NOT NULL AND dimensions > 0 THEN dimensions ELSE NULL END) AS min_dims,",
				"	MAX(CASE WHEN embedding IS NOT NULL AND dimensions > 0 THEN dimensions ELSE NULL END) AS max_dims,",
				"	CONVERT(VARCHAR(19), MAX(updated_at), 120)                               AS last_updated",
				"FROM dbo.mcp_embedding",
				"GROUP BY model_name, entity_type",
				"ORDER BY model_name ASC, entity_type ASC"
			] );
			$stmtRagStats = sqlsrv_query( $connRag, $sqlRagStats );         // Spuštění agregačního dotazu nad tabulkou vektorů
			if ( $stmtRagStats !== false ) {                                // Čtení agregovaných řádků
				while ( $sRow = sqlsrv_fetch_array( $stmtRagStats, SQLSRV_FETCH_ASSOC ) ) { // Průchod statistikou entit
					$mName = (string) ( $sRow['model_name'] ?? '' );        // Název modelu v daném řádku
					$eType = (string) ( $sRow['entity_type'] ?? '' );       // Kód typu entity v tabulce vektorů
					$eKeyLower = strtolower( trim( $eType ) );              // Normalizovaný klíč entity pro sjednocení
					$totalCnt = (int) ( $sRow['total_rows'] ?? 0 );         // Celkový počet řádků entity
					$indexedCnt = (int) ( $sRow['indexed_rows'] ?? 0 );     // Počet zaindexovaných chunků
					$pendingCnt = (int) ( $sRow['pending_rows'] ?? 0 );     // Počet čekajících chunků
					$minDims = isset( $sRow['min_dims'] ) ? (int) $sRow['min_dims'] : 0; // Nejmenší dimenze vektoru
					$maxDims = isset( $sRow['max_dims'] ) ? (int) $sRow['max_dims'] : 0; // Největší dimenze vektoru

					if ( $eKeyLower !== '' AND ! isset( $ragDbDiscoveredEntities[$eKeyLower] ) ) { // Registrace entity nalezené v tabulce vektorů
						$ragDbDiscoveredEntities[$eKeyLower] = '';          // Výchozí prázdný popisek z tabulky vektorů
					}
					if ( $minDims > 0 AND $maxDims > 0 AND $minDims !== $maxDims ) { // Detekce nekonzistentních dimenzí v jednom modelu
						$ragHasWarning = true;                              // Označení varování při smíchaných dimenzích
					}
					if ( strcasecmp( $mName, $ragModel ) === 0 ) {          // Sčítání metrik pro aktivně nakonfigurovaný model
						$ragActiveIndexed += $indexedCnt;                   // Přičtení zaindexovaných řádků aktivního modelu
						$ragActivePending += $pendingCnt;                   // Přičtení čekajících řádků aktivního modelu
						if ( ! isset( $ragEntityCounts[$eKeyLower] ) ) {    // Inicializace součtu pro danou entitu
							$ragEntityCounts[$eKeyLower] = [ 'total' => 0, 'indexed' => 0, 'pending' => 0 ]; // Výchozí počty pro entitu
						}
						$ragEntityCounts[$eKeyLower]['total'] += $totalCnt; // Přičtení celkového počtu řádků entity
						$ragEntityCounts[$eKeyLower]['indexed'] += $indexedCnt; // Přičtení zaindexovaných řádků entity
						$ragEntityCounts[$eKeyLower]['pending'] += $pendingCnt; // Přičtení čekajících řádků entity
					}

					$ragStatsRows[] = [                                     // Uložení řádku pro HTML tabulku
						'model_name'   => $mName,                           // Název modelu uložený v databázi
						'entity_type'  => $eType,                           // Kód typu indexované entity
						'total_rows'   => $totalCnt,                        // Celkový počet chunků
						'indexed_rows' => $indexedCnt,                      // Počet hotových vektorů
						'pending_rows' => $pendingCnt,                      // Počet čekajících ve frontě
						'min_dims'     => $minDims,                         // Minimální dimenze
						'max_dims'     => $maxDims,                         // Maximální dimenze
						'last_updated' => (string) ( $sRow['last_updated'] ?? '---' ) // Poslední čas aktualizace
					];
				}
				sqlsrv_free_stmt( $stmtRagStats );                          // Uvolnění statementu statistiky
			}
		}

		// 4e. Načtení existujících synchronizačních procedur RAG ze systémového katalogu sys.procedures
		$sqlSyncProcs = implode( "\n", [                                    // Výběr všech RAG synchronizačních procedur v databázi
			"SELECT",
			"	SCHEMA_NAME(p.[schema_id])                 AS schema_name,",
			"	p.[name]                                   AS proc_name,",
			"	CONVERT(VARCHAR(19), p.modify_date, 120)   AS modify_date,",
			"	CAST(ep.[value] AS NVARCHAR(500))          AS proc_desc,",
			"	ISNULL(prm.param_list, N'')                AS param_list,",
			"	OBJECT_DEFINITION(p.[object_id])           AS proc_def",
			"FROM sys.procedures AS p",
			"LEFT OUTER JOIN sys.extended_properties AS ep",
			"	ON ep.major_id = p.[object_id]",
			"	AND ep.minor_id = 0",
			"	AND ep.class = 1",
			"	AND ep.[name] = N'MS_Description'",
			"OUTER APPLY (",
			"	SELECT STRING_AGG(pa.[name] + N' ' + UPPER(TYPE_NAME(pa.user_type_id)), N', ') WITHIN GROUP (ORDER BY pa.parameter_id) AS param_list",
			"	FROM sys.parameters AS pa",
			"	WHERE pa.[object_id] = p.[object_id]",
			") AS prm",
			"WHERE p.[name] LIKE N'p!_mcp!_rag!_sync%' ESCAPE N'!'",
			"	OR p.[name] LIKE N'mcp!_rag!_sync%' ESCAPE N'!'",
			"ORDER BY p.[name] ASC"
		] );
		$stmtSyncProcs = sqlsrv_query( $connRag, $sqlSyncProcs );           // Dotaz na existující synchronizační procedury v DB
		if ( $stmtSyncProcs !== false ) {                                   // Zpracování seznamu nalezených procedur
			while ( $pRow = sqlsrv_fetch_array( $stmtSyncProcs, SQLSRV_FETCH_ASSOC ) ) { // Průchod nalezenými sync procedurami
				$pName = (string) ( $pRow['proc_name'] ?? '' );             // Fyzický název uložené procedury
				$pDef = (string) ( $pRow['proc_def'] ?? '' );               // Zdrojová definice procedury z sys.sql_modules
				$pDesc = trim( (string) ( $pRow['proc_desc'] ?? '' ) );     // Volitelný popisek z MS_Description
				$derivedEntity = (string) preg_replace( '/^(p_)?mcp_rag_sync_?/i', '', $pName ); // Odvození entity z názvu procedury

				if ( $pDef !== '' ) {                                       // Přesnější detekce @entity_type přímo z těla procedury
					if ( preg_match( "/@entity_type\\s+VARCHAR\\(\\d+\\)\\s*=\\s*N?'([a-z0-9_]+)'/i", $pDef, $mEnt ) === 1 ) { // Hledání deklarace @entity_type
						$derivedEntity = strtolower( $mEnt[1] );            // Převzetí přesného kódu entity z definice
					} elseif ( preg_match( "/entity_type\\s*=\\s*N?'([a-z0-9_]+)'/i", $pDef, $mEnt ) === 1 ) { // Fallback na porovnání entity_type v MERGE
						$derivedEntity = strtolower( $mEnt[1] );            // Převzetí nalezeného kódu entity
					}
				}
				$derivedEntityLower = strtolower( trim( $derivedEntity ) ); // Normalizovaný název entity pro křížové kontroly

				if ( $derivedEntityLower !== '' ) {                         // Registrace zjištěné entity pro doplnění rag_entity_types.php
					$ragExistingSyncEntities[] = $derivedEntityLower;       // Záznam entity s existující sync procedurou pro kontrolu kolizí
					$prevHint = $ragDbDiscoveredEntities[$derivedEntityLower] ?? ''; // Dosavadní návrh popisku entity
					if ( $prevHint === '' OR $pDesc !== '' ) {              // Přednost popisu z MS_Description, pokud existuje
						$ragDbDiscoveredEntities[$derivedEntityLower] = $pDesc; // Uložení návrhu popisku pro editor
					}
				}

				$inCandGate = '—';                                          // Výchozí stav pokrytí v p_mcp_rag_search_candidates
				$inCandClass = 'rag-muted';                                 // Výchozí CSS třída pro neznámé pokrytí
				if ( $derivedEntityLower !== '' AND $candProcDef !== '' ) { // Kontrola, zda bezpečnostní brána zná danou entitu
					$quotedEnt = "'" . $derivedEntityLower . "'";           // Hledaný SQL řetězcový literál entity v bráně
					if ( stripos( $candProcDef, $quotedEnt ) !== false ) {  // Entita je nalezená v definici procedury p_mcp_rag_search_candidates
						$inCandGate = '✅ Ano';                             // Potvrzené pokrytí v bezpečnostní proceduře
						$inCandClass = 'ok';                                // Zelená CSS třída pro potvrzení
					} else {                                                // Entita zatím není obsloužena v bezpečnostní bráně
						$inCandGate = '⚠️ Chybí v bráně';                   // Upozornění na chybějící větev oprávnění
						$inCandClass = 'warn';                              // Oranžová CSS třída pro varování
					}
				}

				$entStat = $ragEntityCounts[$derivedEntityLower] ?? null;   // Dohledání počtu řádků v dbo.mcp_embedding
				$ragSyncProcs[] = [                                         // Uložení záznamu pro tabulku procedur
					'schema_name' => (string) ( $pRow['schema_name'] ?? 'dbo' ), // Databázové schéma procedury
					'proc_name'   => $pName,                                // Název synchronizační procedury
					'entity_type' => ( $derivedEntityLower !== '' ) ? $derivedEntityLower : '—', // Zjištěný kód entity_type
					'param_list'  => (string) ( $pRow['param_list'] ?? '' ), // Seznam parametrů z sys.parameters
					'modify_date' => (string) ( $pRow['modify_date'] ?? '---' ), // Datum poslední úpravy procedury
					'proc_desc'   => $pDesc,                                // Volitelný popis z MS_Description
					'proc_def'    => $pDef,                                 // Tělo procedury pro náhled v UI
					'cand_status' => $inCandGate,                           // Stav pokrytí v p_mcp_rag_search_candidates
					'cand_class'  => $inCandClass,                          // CSS třída pro stav pokrytí v bráně
					'emb_total'   => is_array( $entStat ) ? $entStat['total'] : 0, // Celkem řádků entity v mcp_embedding
					'emb_indexed' => is_array( $entStat ) ? $entStat['indexed'] : 0, // Počet zaindexovaných řádků entity
					'emb_pending' => is_array( $entStat ) ? $entStat['pending'] : 0 // Počet čekajících řádků entity
				];
			}
			sqlsrv_free_stmt( $stmtSyncProcs );                             // Uvolnění statementu seznamu procedur
		}

		$ragExistingSyncEntities = array_values( array_unique( $ragExistingSyncEntities ) ); // Deduplikace seznamu existujících entit

		if ( count( $ragSyncProcs ) > 0 ) {                                 // V databázi existuje alespoň jedna synchronizační procedura
			$syncNames = array_map( fn( $item ) => $item['proc_name'], $ragSyncProcs ); // Extrakce názvů procedur pro detail
			$ragChecks[] = [                                                // Zápis OK pro nalezené synchronizační procedury
				'name'   => 'Synchronizační procedury (p_mcp_rag_sync_*)',
				'class'  => 'ok',
				'status' => '✅ Nalezeno: ' . count( $ragSyncProcs ),       // Počet nalezených synchronizačních procedur
				'detail' => 'Nalezené procedury v DB: ' . implode( ', ', $syncNames ) . '.' // Výpis názvů nalezených procedur
			];
		} else {                                                            // V databázi zatím není žádná synchronizační procedura
			$ragHasWarning = true;                                          // Bez synchronizace zůstane tabulka prázdná
			$ragChecks[] = [                                                // Zápis varování o chybějící synchronizační proceduře
				'name'   => 'Synchronizační procedury (p_mcp_rag_sync_*)',
				'class'  => 'warn',
				'status' => '⚠️ Žádná nenalezena',
				'detail' => 'V rozbalovací sekci níže můžete vygenerovat SQL prototyp nové procedury p_mcp_rag_sync_<entita>.'
			];
		}
	}
} else {                                                                    // DB autentizace selhala, nelze ověřit DB vrstvu RAG
	$ragHasCriticalError = true;                                            // Bez DB spojení nelze indexovat
	$ragChecks[] = [                                                        // Zápis chyby DB vrstvy pro RAG
		'name'   => 'Databázová vrstva RAG',
		'class'  => 'error',
		'status' => '❌ Nelze ověřit (DB chyba)',
		'detail' => 'Opravte nejprve připojení a autentizaci k MS SQL Serveru.'
	];
}

// 5. Načtení slovníku www/rag_entity_types.php (include) a sloučení s entitami z DB
$ragEntityFilePath = __DIR__ . '/rag_entity_types.php';                     // Cesta ke sdílenému slovníku RAG entit
$ragEntityFileExists = file_exists( $ragEntityFilePath );                   // Ověření existence souboru na disku
$ragFileEntityTypes = [];                                                   // Původní položky načtené ze souboru rag_entity_types.php

if ( $ragEntityFileExists ) {                                               // Načtení existujícího pole přes include
	$rag_entity_types = [];                                                 // Lokální inicializace cílového pole před include
	$rag_entity_type = null;                                                // Pojistka pro jednotné číslo proměnné v souboru
	include $ragEntityFilePath;                                             // Vložení souboru se slovníkem entit

	$loadedRaw = [];                                                        // Pracovní pole pro normalizaci položek ze souboru
	if ( is_array( $rag_entity_types ) AND count( $rag_entity_types ) > 0 ) { // Prioritní čtení $rag_entity_types
		$loadedRaw = $rag_entity_types;                                     // Převzetí načteného slovníku
	} elseif ( is_array( $rag_entity_type ) AND count( $rag_entity_type ) > 0 ) { // Fallback při použití $rag_entity_type
		$loadedRaw = $rag_entity_type;                                      // Převzetí záložního pole
	}

	foreach ( $loadedRaw as $rawKey => $rawVal ) {                          // Normalizace načtených položek se zachováním pořadí
		$cleanKey = strtolower( trim( (string) $rawKey ) );                 // Očištění klíče entity
		if ( $cleanKey === '' ) {                                           // Přeskočení prázdného klíče
			continue;
		}
		$ragFileEntityTypes[$cleanKey] = trim( (string) $rawVal );          // Zachování existujícího popisu ze souboru
	}
}

$ragMergedEntityRows = [];                                                  // Sloučený přehled položek pro editor a generování PHP souboru
$ragMissingInFileKeys = [];                                                 // Klíče nalezené v DB, které zatím chybí v rag_entity_types.php

// 5a. Zachování všech stávajících položek ze souboru (včetně entit, které v aktuální DB neexistují)
foreach ( $ragFileEntityTypes as $eKey => $eDesc ) {                        // Průchod původními položkami z rag_entity_types.php
	$inDbNow = array_key_exists( $eKey, $ragDbDiscoveredEntities );         // Kontrola přítomnosti entity v aktuální DB
	$indexedForActive = isset( $ragEntityCounts[$eKey] ) ? $ragEntityCounts[$eKey]['indexed'] : 0; // Počet zaindexovaných vektorů v DB
	if ( $inDbNow AND $indexedForActive > 0 ) {                             // Entita je v souboru i reálně zaindexovaná v DB
		$stLabel = '✅ V souboru & zaindexováno (' . $indexedForActive . ')'; // Stav aktivní entity v průniku pro AI
		$stClass = 'ok';                                                    // Zelená CSS třída pro připravenou entitu
	} elseif ( $inDbNow ) {                                                 // Entita je v souboru i v DB, ale bez spočítaných vektorů
		$stLabel = '⚠️ V souboru & DB (0 vektorů)';                         // Stav čekající na spuštění indexeru
		$stClass = 'warn';                                                  // Oranžová CSS třída pro rozpracovanou entitu
	} else {                                                                // Entita v aktuální DB neexistuje, ale zůstává v souboru
		$stLabel = 'ℹ️ Jen v souboru (ponecháno)';                          // Zachování položky pro jiné instance / budoucí použití
		$stClass = 'rag-muted';                                             // Tlumená CSS třída pro zachovanou položku
	}

	$ragMergedEntityRows[] = [                                              // Přidání existující položky do tabulky editoru
		'key'    => $eKey,                                                  // Klíč entity_type
		'desc'   => $eDesc,                                                 // Popis entity načtený ze souboru
		'status' => $stLabel,                                               // Stav shody se stávající DB
		'class'  => $stClass                                                // CSS třída stavového štítku
	];
}

// 5b. Doplnění chybějících entit zjištěných v databázi (ze sync procedur nebo dbo.mcp_embedding)
ksort( $ragDbDiscoveredEntities );                                          // Abecední řazení nově doplňovaných klíčů
foreach ( $ragDbDiscoveredEntities as $dbKey => $dbHint ) {                 // Průchod entitami nalezenými v databázi
	if ( array_key_exists( $dbKey, $ragFileEntityTypes ) ) {                // Položka už v souboru existuje
		continue;
	}
	$ragMissingInFileKeys[] = $dbKey;                                       // Záznam chybějícího klíče v souboru
	$ragMergedEntityRows[] = [                                              // Automatické doplnění chybějící entity do editoru
		'key'    => $dbKey,                                                 // Nově zjištěný klíč entity_type
		'desc'   => $dbHint,                                                // Předvyplnění popisem z MS_Description nebo prázdné
		'status' => '🆕 Chybí v souboru (doplněno)',                        // Označení automaticky doplněné položky
		'class'  => 'warn'                                                  // Oranžové zvýraznění nutnosti uložit soubor
	];
}

if ( ! $ragEntityFileExists ) {                                             // Soubor rag_entity_types.php na disku chybí
	$ragHasWarning = true;                                                  // Upozornění na chybějící slovník pro McpRegistry
	$ragChecks[] = [                                                        // Zápis varování o chybějícím souboru
		'name'   => 'Slovník entit (rag_entity_types.php)',
		'class'  => 'warn',
		'status' => '⚠️ Soubor chybí',
		'detail' => 'Stáhněte nebo zkopírujte vygenerovaný www/rag_entity_types.php níže.'
	];
} elseif ( count( $ragMissingInFileKeys ) > 0 ) {                           // V souboru chybí entity nalezené v databázi
	$ragHasWarning = true;                                                  // Upozornění na neúplný slovník
	$ragChecks[] = [                                                        // Zápis varování o chybějících klíčích
		'name'   => 'Slovník entit (rag_entity_types.php)',
		'class'  => 'warn',
		'status' => '⚠️ Chybí v souboru: ' . count( $ragMissingInFileKeys ), // Počet automaticky doplněných klíčů
		'detail' => 'Doplněné klíče z DB: ' . implode( ', ', $ragMissingInFileKeys ) . '. Upravte popisy a uložte aktualizovaný soubor níže.' // Seznam chybějících klíčů
	];
} elseif ( count( $ragFileEntityTypes ) === 0 ) {                           // Soubor existuje, ale pole je prázdné
	$ragHasWarning = true;                                                  // Prázdné pole nepředá AI žádný enum
	$ragChecks[] = [                                                        // Zápis varování o prázdném poli
		'name'   => 'Slovník entit (rag_entity_types.php)',
		'class'  => 'warn',
		'status' => '⚠️ Prázdné pole (0 entit)',
		'detail' => 'Soubor www/rag_entity_types.php existuje, ale neobsahuje žádné typy entit.'
	];
} else {                                                                    // Všechny DB entity jsou ve slovníku pokryté
	$ragChecks[] = [                                                        // Zápis OK pro kompletní slovník entit
		'name'   => 'Slovník entit (rag_entity_types.php)',
		'class'  => 'ok',
		'status' => '✅ OK (' . count( $ragFileEntityTypes ) . ' entit)',   // Počet položek v souboru
		'detail' => 'Všechny entity zjištěné v aktuální DB jsou zapsány v www/rag_entity_types.php.'
	];
}

// Vygenerování výchozího obsahu souboru www/rag_entity_types.php (jediný příkaz bez uzavírací značky)
$ragEntityVarToken = chr( 36 ) . 'rag_entity_types';                        // Bezpečné složení názvu proměnné bez literálu dolaru
$ragPhpOpenTag = '<' . '?php';                                              // Bezpečné složení otevírací PHP značky pro náhled
$ragEntityPhpLines = [ $ragPhpOpenTag ];                                    // Řádky generovaného souboru rag_entity_types.php
if ( count( $ragMergedEntityRows ) === 0 ) {                                // Prázdné pole bez nalezených položek
	$ragEntityPhpLines[] = $ragEntityVarToken . ' = array();';              // Jediný inicializační příkaz prázdného pole
} else {                                                                    // Naplněné pole se zarovnanými operátory =>
	$maxEntityKeyLen = 0;                                                   // Nejdelší klíč pro zarovnání mezerami
	foreach ( $ragMergedEntityRows as $eRow ) {                             // Výpočet maximální délky klíče v apostrofech
		$kLen = strlen( $eRow['key'] );                                     // Délka ASCII klíče entity_type
		if ( $kLen > $maxEntityKeyLen ) {                                   // Aktualizace maxima délky klíče
			$maxEntityKeyLen = $kLen;                                       // Uložení nového maxima
		}
	}
	$ragEntityPhpLines[] = $ragEntityVarToken . ' = array(';                // Začátek jediného příkazu inicializace pole
	foreach ( $ragMergedEntityRows as $eRow ) {                             // Sestavení jednotlivých položek klíč => popis
		$escKey = str_replace( [ '\\', "'" ], [ '\\\\', "\\'" ], $eRow['key'] ); // Bezpečné escapování klíče pro PHP apostrofy
		$escDesc = str_replace( [ '\\', "'" ], [ '\\\\', "\\'" ], $eRow['desc'] ); // Bezpečné escapování popisu pro PHP apostrofy
		$padSpaces = str_repeat( ' ', max( 1, ( $maxEntityKeyLen - strlen( $eRow['key'] ) ) + 1 ) ); // Zarovnání šipky => mezerami
		$ragEntityPhpLines[] = "\t'" . $escKey . "'" . $padSpaces . "=> '" . $escDesc . "',"; // Řádek položky pole s tabulátorem
	}
	$ragEntityPhpLines[] = ');';                                            // Konec příkazu inicializace pole
}
$ragEntityTypesCode = implode( "\n", $ragEntityPhpLines ) . "\n";           // Kompletní text souboru rag_entity_types.php

// Souhrnný stav RAG pro horní status-box
if ( $ragHasCriticalError ) {                                               // Alespoň jedna kritická prerekvizita chybí
	$ragSummaryStatus = '❌ Neprovozuschopné — viz detailní diagnostika RAG níže'; // Chybové shrnutí v horním boxu
	$ragSummaryClass = 'error';                                             // Červená CSS třída pro chybu
} elseif ( $ragHasWarning ) {                                               // Připraveno s výhradami (např. neregistrovaný search_rag nebo fallback model)
	$ragSummaryStatus = '⚠️ Částečně připraveno (' . $ragModel . ', zaindexováno: ' . $ragActiveIndexed . ', fronta: ' . $ragActivePending . ')'; // Varovné shrnutí
	$ragSummaryClass = 'warn';                                              // Oranžová CSS třída pro varování
} else {                                                                    // Všechny prerekvizity RAG indexování jsou v pořádku
	$ragSummaryStatus = '✅ Připraveno (' . $ragModel . ', zaindexováno: ' . $ragActiveIndexed . ', fronta: ' . $ragActivePending . ')'; // Úspěšné shrnutí
	$ragSummaryClass = 'ok';                                                // Zelená CSS třída pro úspěch
}

// Neutrální výchozí SQL prototyp nové synchronizační procedury (nezasahuje do existujících entit)
$ragTemplatePlaceholderEntity = 'nova_entita';                              // Neutrální název entity v nezadané šabloně
$ragTemplatePlaceholderSource = 'dbo.zdrojova_tabulka';                     // Neutrální zdrojový objekt v nezadané šabloně
$ragModelSql = str_replace( "'", "''", $ragModel );                         // Bezpečné escapování apostrofů pro SQL literál modelu
$ragActionToken = chr( 36 ) . 'action';                                     // Bezpečné sestavení klíčového slova OUTPUT $action v T-SQL
$ragSyncTemplateSql = implode( "\n", [                                      // Sestavení kompletní T-SQL šablony pro MSSQL 2019
	"/*",
	"	RAG synchronizační procedura pro entitu: " . $ragTemplatePlaceholderEntity, // Hlavičkový komentář s neutrální entitou
	"	Zdroj:  " . $ragTemplatePlaceholderSource,                          // Hlavičkový komentář se zdrojovým objektem
	"	Popis:  Naplní / aktualizuje texty v dbo.mcp_embedding přes MERGE a SHA2_256.",
	"	        Při změně obsahu nastaví embedding = NULL, aby jej CLI indexer přepočítal.",
	"	        Po nasazení doplňte popis entity do www/rag_entity_types.php (přes mode=info).",
	"*/",
	"EXECUTE dbo.dropni 'p_mcp_rag_sync_" . $ragTemplatePlaceholderEntity . "'", // Standardní Ramses úklid před založením procedury
	"GO",
	"",
	"CREATE PROCEDURE dbo.p_mcp_rag_sync_" . $ragTemplatePlaceholderEntity, // Hlavička synchronizační procedury dle konvence
	"	@model_name     VARCHAR(100) = '" . $ragModelSql . "', -- Název cílového embedding modelu v Ollamě", // Výchozí model z konfigurace
	"	@delete_missing BIT          = 1                    -- 1 = smaže z dbo.mcp_embedding záznamy odstraněné ze zdroje",
	"AS",
	"BEGIN",
	"	SET NOCOUNT ON;",
	"	SET XACT_ABORT ON;",
	"",
	"	DECLARE @entity_type VARCHAR(50) = '" . $ragTemplatePlaceholderEntity . "'; -- Identifikátor entity v dbo.mcp_embedding a search_rag", // Kód entity pro filtrování
	"",
	"	SET @model_name = LTRIM(RTRIM(ISNULL(@model_name, '')));",
	"	IF @model_name = ''",
	"	BEGIN",
	"		THROW 50010, N'Parametr @model_name nesmí být prázdný.', 1;",
	"	END",
	"",
	"	-- 1. Příprava zdrojových textů (upravte SELECT podle struktury zdrojové tabulky/pohledu)",
	"	IF OBJECT_ID('tempdb..#rag_src') IS NOT NULL",
	"	BEGIN",
	"		DROP TABLE #rag_src;",
	"	END",
	"",
	"	CREATE TABLE #rag_src (",
	"		entity_key   VARCHAR(64)   NOT NULL,",
	"		chunk_index  INT           NOT NULL,",
	"		heading      NVARCHAR(300) NOT NULL,",
	"		content      NVARCHAR(MAX) NOT NULL,",
	"		content_hash VARBINARY(32) NOT NULL,",
	"		PRIMARY KEY CLUSTERED (entity_key, chunk_index)",
	"	);",
	"",
	"	;WITH RawSource AS (",
	"		SELECT",
	"			CONVERT(VARCHAR(64), s.entity_id)              AS entity_key, -- TODO: primární klíč entity (shodný s p_mcp_rag_search_candidates)",
	"			0                                              AS chunk_index,",
	"			LEFT(LTRIM(RTRIM(ISNULL(s.[name], N''))), 300) AS heading,    -- TODO: název/nadpis záznamu",
	"			LTRIM(RTRIM(ISNULL(s.descrip, N'')))           AS content     -- TODO: souhrnný text k vektorizaci",
	"		FROM " . $ragTemplatePlaceholderSource . " AS s",               // Zdrojová tabulka nebo pohled entity
	"		WHERE 1 = 1                                                       -- TODO: vyřaďte smazané nebo neaktivní záznamy",
	"	)",
	"	INSERT INTO #rag_src (entity_key, chunk_index, heading, content, content_hash)",
	"	SELECT",
	"		r.entity_key,",
	"		r.chunk_index,",
	"		r.heading,",
	"		r.content,",
	"		HASHBYTES('SHA2_256', r.heading + NCHAR(10) + r.content) AS content_hash",
	"	FROM RawSource AS r",
	"	WHERE r.entity_key <> ''",
	"		AND (r.heading <> N'' OR r.content <> N'');",
	"",
	"	-- 2. Inkrementální synchronizace (invaliduje vektor jen při změně content_hash)",
	"	DECLARE @changes TABLE (",
	"		merge_action NVARCHAR(10) NOT NULL",
	"	);",
	"",
	"	MERGE dbo.mcp_embedding AS tgt",
	"	USING #rag_src AS src",
	"		ON tgt.model_name  = @model_name",
	"		AND tgt.entity_type = @entity_type",
	"		AND tgt.entity_key  = src.entity_key",
	"		AND tgt.chunk_index = src.chunk_index",
	"	WHEN MATCHED",
	"		AND (tgt.content_hash IS NULL OR tgt.content_hash <> src.content_hash)",
	"	THEN",
	"		UPDATE SET",
	"			tgt.heading      = src.heading,",
	"			tgt.content      = src.content,",
	"			tgt.content_hash = src.content_hash,",
	"			tgt.dimensions   = 0,",
	"			tgt.embedding    = NULL, -- Zneplatnění vektoru -> zařadí řádek do fronty pro rag_indexer.php",
	"			tgt.updated_at   = SYSDATETIME()",
	"	WHEN NOT MATCHED BY TARGET",
	"	THEN",
	"		INSERT (",
	"			model_name,",
	"			entity_type,",
	"			entity_key,",
	"			chunk_index,",
	"			heading,",
	"			content,",
	"			content_hash,",
	"			dimensions,",
	"			embedding,",
	"			updated_at",
	"		)",
	"		VALUES (",
	"			@model_name,",
	"			@entity_type,",
	"			src.entity_key,",
	"			src.chunk_index,",
	"			src.heading,",
	"			src.content,",
	"			src.content_hash,",
	"			0,",
	"			NULL,",
	"			SYSDATETIME()",
	"		)",
	"	WHEN NOT MATCHED BY SOURCE",
	"		AND @delete_missing = 1",
	"		AND tgt.model_name  = @model_name",
	"		AND tgt.entity_type = @entity_type",
	"	THEN",
	"		DELETE",
	"	OUTPUT " . $ragActionToken . " INTO @changes (merge_action);",      // Sběr počtu vložených, zneplatněných a smazaných řádků
	"",
	"	DROP TABLE #rag_src;",
	"",
	"	-- 3. Souhrn provedených změn",
	"	SELECT",
	"		@entity_type                                                                 AS entity_type,",
	"		@model_name                                                                  AS model_name,",
	"		ISNULL(SUM(CASE WHEN merge_action = N'INSERT' THEN 1 ELSE 0 END), 0)         AS inserted_rows,",
	"		ISNULL(SUM(CASE WHEN merge_action = N'UPDATE' THEN 1 ELSE 0 END), 0)         AS invalidated_rows,",
	"		ISNULL(SUM(CASE WHEN merge_action = N'DELETE' THEN 1 ELSE 0 END), 0)         AS deleted_rows",
	"	FROM @changes;",
	"END;",
	"GO"
] );
?>
<!DOCTYPE html>
<html lang="cs">
<head>
	<meta charset="UTF-8">
	<title>RamsesMcp Info & Diagnostic</title>
	<style>
		body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; line-height: 1.6; color: #333; max-width: 1200px; margin: 2rem auto; background: #f0f2f5; padding: 0 1rem; }
		.card { background: white; padding: 1.5rem; border-radius: 12px; box-shadow: 0 4px 15px rgba(0,0,0,0.08); margin-bottom: 1.5rem; }
		h1, h2, h3 { margin-top: 0; color: #1a202c; }
		.ok { color: #1e7e34; font-weight: bold; }
		.error { color: #d93025; font-weight: bold; }
		.warn { color: #b7791f; font-weight: bold; }
		.rag-actions { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; margin-top: 12px; margin-bottom: 12px; }
		.rag-actions input[type="text"] { flex: 1 1 220px; padding: 8px 10px; border: 1px solid #cbd5e0; border-radius: 4px; font-size: 0.92rem; }
		.rag-subhead { margin-top: 1.25rem; margin-bottom: 0.5rem; font-size: 1.05rem; color: #2d3748; }
		.rag-row-active { background: #f0fff4; }
		.rag-muted { color: #718096; font-size: 0.9rem; }
		.rag-field-group { display: flex; flex-direction: column; flex: 1 1 200px; }
		.rag-field-group label { font-size: 0.82rem; font-weight: bold; color: #4a5568; margin-bottom: 3px; }
		.rag-desc-input { width: 100%; box-sizing: border-box; padding: 6px 8px; border: 1px solid #cbd5e0; border-radius: 4px; font-size: 0.9rem; }
		.template-toolbar { position: absolute; top: 10px; right: 10px; display: flex; gap: 8px; }
		.template-toolbar .btn-copy { position: static; }
		.rag-collapsible { margin-top: 1.25rem; border: 1px solid #e2e8f0; border-radius: 8px; background: #f8fafc; padding: 0.75rem 1rem; }
		.rag-collapsible > summary { cursor: pointer; font-weight: 600; font-size: 1rem; color: #2d3748; list-style-position: outside; margin-left: 1rem; }
		.rag-collapsible-body { margin-top: 0.9rem; padding-top: 0.75rem; border-top: 1px solid #e2e8f0; }
		.rag-collapsible-inner { margin-top: 1rem; background: #ffffff; }
		
		/* Optimalizovaný diagnostický box pro úsporu místa */
		.status-box { padding: 8px 12px; border-radius: 6px; background: #f8fafc; border: 1px solid #e2e8f0; line-height: 1.3; }
		.status-box p { margin: 4px 0; font-size: 0.95rem; }
		
		table { width: 100%; border-collapse: collapse; margin-top: 1rem; }
		th, td { text-align: left; padding: 12px 15px; border-bottom: 1px solid #edf2f7; vertical-align: top; }
		th { background: #f8f9fa; color: #4a5568; text-transform: uppercase; font-size: 0.85rem; }
		.test-wrapper { display: none; background: #fdfdfd; border: 2px solid #3182ce; padding: 1.5rem; border-radius: 8px; margin-top: 10px; }
		.parameter-section { margin-bottom: 1.5rem; padding-bottom: 1rem; border-bottom: 1px dashed #cbd5e0; }
		.response-section { background: #fff; padding: 10px; border: 1px solid #e2e8f0; min-height: 50px; overflow-x: auto; }
		.input-group { margin-bottom: 0.8rem; }
		.input-group label { display: block; font-weight: bold; font-size: 0.9rem; margin-bottom: 4px; }
		.input-group input { width: 100%; max-width: 400px; padding: 8px; border: 1px solid #cbd5e0; border-radius: 4px; }
		button { background: #3182ce; color: white; border: none; padding: 8px 16px; border-radius: 6px; cursor: pointer; font-weight: 600; }
		button:hover { background: #2b6cb0; }
		button.btn-test { background: #38a169; }
		button.btn-template { background: #d69e2e; color: #fff; }
		
		.code-template { 
			background: #1a202c; 
			color: #e2e8f0; 
			padding: 15px; 
			border-radius: 8px; 
			overflow-x: auto; 
			font-family: "Cascadia Code", monospace; 
			font-size: 0.85rem; 
			tab-size: 4; 
			margin-bottom: 0; 
			white-space: pre-wrap; 
			word-wrap: break-word; 
			max-width: 100%; 
			box-sizing: border-box; 
		}
		.template-container { 
			position: relative; 
			max-width: 100%; 
			margin-top: 10px; 
		}
		.btn-copy { 
			position: absolute; 
			top: 10px; 
			right: 10px; 
			background: #4a5568; 
			color: #fff; 
			border: 1px solid #718096; 
			padding: 5px 12px; 
			border-radius: 6px; 
			font-size: 0.85rem; 
			cursor: pointer; 
			transition: all 0.2s ease; 
			opacity: 0.9; 
		}
		.btn-copy:hover { 
			background: #2d3748; 
			opacity: 1; 
			box-shadow: 0 2px 4px rgba(0,0,0,0.2); 
		}
	</style>
</head>
<body>

	<div class="card">
		<h1>🔍 RamsesMcp Info Dashboard</h1>
		<div class="status-box">
			<p><strong>Stav autentizace DB:</strong> <span class="<?php echo $dbClass; ?>"><?php echo htmlspecialchars($dbStatus); ?></span></p>
			<p><strong>Stav Ollama API:</strong> <span class="<?php echo $ollamaClass; ?>"><?php echo $ollamaStatus; ?></span></p>
			<p><strong>Ollama URL:</strong> <?php
				if ( ! $ollamaHasKey ) {                                            // Chybějící klíč ollama_url v rcfg souboru
					echo '<code>' . htmlspecialchars( $ollamaUrl, ENT_QUOTES, 'UTF-8' ) . '</code> <span class="warn">(výchozí — klíč <code>ollama_url</code> v <code>rcfg_' . htmlspecialchars( $ragHostSafe, ENT_QUOTES, 'UTF-8' ) . '.php</code> chybí)</span>'; // Výpis výchozí adresy s upozorněním
				} elseif ( $ollamaUrlRaw === '' ) {                                 // Prázdný klíč ollama_url v konfiguraci
					echo '<span class="error">(prázdná hodnota v <code>rcfg_' . htmlspecialchars( $ragHostSafe, ENT_QUOTES, 'UTF-8' ) . '.php</code>)</span>'; // Hlášení prázdné hodnoty v rcfg souboru
				} else {                                                            // Explicitně zadaná adresa v rcfg souboru
					echo '<code>' . htmlspecialchars( $ollamaUrlRaw, ENT_QUOTES, 'UTF-8' ) . '</code>'; // Výpis přesné hodnoty parametru ollama_url
				}
			?></p>
			<p><strong>Stav RAG indexování:</strong> <span class="<?php echo htmlspecialchars( $ragSummaryClass, ENT_QUOTES, 'UTF-8' ); ?>">
				<?php echo htmlspecialchars( $ragSummaryStatus, ENT_QUOTES, 'UTF-8' ); ?>
			</span></p>
			<p><strong>Server:</strong> <code><?php echo htmlspecialchars($config['db']['server'] ?? '---'); ?></code></p>
			<p><strong>Databáze:</strong> <code><?php echo htmlspecialchars($config['db']['options']['Database'] ?? '---'); ?></code></p>
			<p><strong>Verze MCP:</strong> <code><?php echo htmlspecialchars($config['mcp']['version'] ?? '---'); ?></code></p>
			<p><strong>Base URL:</strong> <a href="<?php echo htmlspecialchars($config['mcp']['base_url'] ?? '#'); ?>" target="_blank" style="color: #3182ce; text-decoration: none;"><code><?php echo htmlspecialchars($config['mcp']['base_url'] ?? '---'); ?></code></a></p>
		</div>
	</div>

	<div class="card">
		<h2>🧠 RAG Indexování &amp; Diagnostika</h2>
		<table>
			<thead>
				<tr>
					<th style="width: 26%;">Komponenta</th>
					<th style="width: 26%;">Stav</th>
					<th>Detail</th>
				</tr>
			</thead>
			<tbody>
				<?php
				foreach ( $ragChecks as $chk ):                                     // Průchod jednotlivými diagnostickými kontrolami RAG
				?>
				<tr>
					<td><strong><?php echo htmlspecialchars( $chk['name'], ENT_QUOTES, 'UTF-8' ); ?></strong></td>
					<td><span class="<?php echo htmlspecialchars( $chk['class'], ENT_QUOTES, 'UTF-8' ); ?>">
						<?php echo htmlspecialchars( $chk['status'], ENT_QUOTES, 'UTF-8' ); ?>
					</span></td>
					<td><?php echo htmlspecialchars( $chk['detail'], ENT_QUOTES, 'UTF-8' ); ?></td>
				</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<h3 class="rag-subhead">Stav fronty a vektorů v <code>dbo.mcp_embedding</code></h3>
		<?php if ( ! $ragHasTable ): ?>
			<p class="rag-muted">Tabulka <code>dbo.mcp_embedding</code> zatím v databázi neexistuje.</p>
		<?php elseif ( count( $ragStatsRows ) === 0 ): ?>
			<p class="rag-muted">Tabulka <code>dbo.mcp_embedding</code> je prázdná (0 záznamů). Nejprve naplňte texty synchronizační procedurou v DB.</p>
		<?php else: ?>
			<table>
				<thead>
					<tr>
						<th>Model</th>
						<th>Entita</th>
						<th>Celkem</th>
						<th>Zaindexováno</th>
						<th>Čeká ve frontě</th>
						<th>Dimenze</th>
						<th>Poslední aktualizace</th>
					</tr>
				</thead>
				<tbody>
					<?php
					foreach ( $ragStatsRows as $st ):                               // Průchod agregovanou statistikou fronty RAG
						$isActiveRow = ( strcasecmp( $st['model_name'], $ragModel ) === 0 ); // Zvýraznění řádků aktivního modelu
						$dimLabel = '---';                                          // Výchozí popisek dimenze před zaindexováním
						if ( $st['min_dims'] > 0 ) {                                // Formátování dimenzí uložených vektorů
							$dimLabel = ( $st['min_dims'] === $st['max_dims'] ) ? ( (string) $st['min_dims'] ) : ( $st['min_dims'] . '–' . $st['max_dims'] . ' ⚠️' ); // Detekce rozdílných dimenzí
						}
						$pendingClass = ( $st['pending_rows'] > 0 ) ? 'warn' : 'ok'; // Barevné zvýraznění čekajících řádků ve frontě
					?>
					<tr class="<?php echo $isActiveRow ? 'rag-row-active' : ''; ?>">
						<td><code><?php echo htmlspecialchars( $st['model_name'], ENT_QUOTES, 'UTF-8' ); ?></code></td>
						<td><code><?php echo htmlspecialchars( $st['entity_type'], ENT_QUOTES, 'UTF-8' ); ?></code></td>
						<td><?php echo $st['total_rows']; ?></td>
						<td class="ok"><?php echo $st['indexed_rows']; ?></td>
						<td class="<?php echo $pendingClass; ?>">
							<?php echo $st['pending_rows']; ?>
						</td>
						<td><?php echo htmlspecialchars( $dimLabel, ENT_QUOTES, 'UTF-8' ); ?></td>
						<td><code><?php echo htmlspecialchars( $st['last_updated'], ENT_QUOTES, 'UTF-8' ); ?></code></td>
					</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>

		<h3 class="rag-subhead">Slovník entit pro AI (<code>www/rag_entity_types.php</code>)</h3>
		<p class="rag-muted" style="margin-top: 0;">Stávající položky ze souboru zůstávají zachovány (i když v aktuální DB neexistují); chybějící typy zjištěné v DB jsou automaticky doplněny. Popisy lze upravit a výsledný soubor stáhnout nebo zkopírovat.</p>
		<?php if ( count( $ragMergedEntityRows ) > 0 ): ?>
			<table id="rag_entity_types_table">
				<thead>
					<tr>
						<th style="width: 22%;">Klíč (<code>entity_type</code>)</th>
						<th style="width: 28%;">Stav</th>
						<th>Popis pro AI (v <code>McpRegistry.php</code>)</th>
					</tr>
				</thead>
				<tbody>
					<?php
					foreach ( $ragMergedEntityRows as $etRow ):                     // Průchod sloučeným slovníkem RAG entit
					?>
					<tr>
						<td><code><?php echo htmlspecialchars( $etRow['key'], ENT_QUOTES, 'UTF-8' ); ?></code></td>
						<td><span class="<?php echo htmlspecialchars( $etRow['class'], ENT_QUOTES, 'UTF-8' ); ?>">
							<?php echo htmlspecialchars( $etRow['status'], ENT_QUOTES, 'UTF-8' ); ?>
						</span></td>
						<td>
							<input type="text" class="rag-desc-input"
								data-entity-key="<?php echo htmlspecialchars( $etRow['key'], ENT_QUOTES, 'UTF-8' ); ?>"
								value="<?php echo htmlspecialchars( $etRow['desc'], ENT_QUOTES, 'UTF-8' ); ?>"
								oninput="updateRagEntityTypesCode()"
								placeholder="Stručný český popis entity pro AI...">
						</td>
					</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<div class="template-container">
			<div class="template-toolbar">
				<button type="button" class="btn-copy" onclick="copyTemplate(this, 'rag_entity_types_code')">📋 Kopírovat</button>
				<button type="button" class="btn-copy" onclick="downloadRagEntityTypes()">💾 Stáhnout rag_entity_types.php</button>
			</div>
			<pre class="code-template" id="rag_entity_types_code"><code><?php echo htmlspecialchars( $ragEntityTypesCode, ENT_QUOTES, 'UTF-8' ); ?></code></pre>
		</div>

		<details class="rag-collapsible">
			<summary>⚙️ Synchronizační procedury (<code>p_mcp_rag_sync_*</code>) &amp; prototyp nové procedury — v DB: <?php echo count( $ragSyncProcs ); ?></summary>
			<div class="rag-collapsible-body">
				<h3 class="rag-subhead" style="margin-top: 0;">Existující synchronizační procedury v databázi</h3>
				<?php if ( count( $ragSyncProcs ) === 0 ): ?>
					<p class="rag-muted">V databázi zatím nebyla nalezena žádná procedura odpovídající masce <code>p_mcp_rag_sync*</code> ani <code>mcp_rag_sync*</code>.</p>
				<?php else: ?>
					<table>
						<thead>
							<tr>
								<th>Procedura</th>
								<th>Entita (<code>entity_type</code>)</th>
								<th>Parametry &amp; popis</th>
								<th>Brána <code>candidates</code></th>
								<th>Řádky (aktivní model)</th>
								<th>Změněno</th>
								<th>SQL</th>
							</tr>
						</thead>
						<tbody>
							<?php
							foreach ( $ragSyncProcs as $spIdx => $sp ):             // Průchod nalezenými synchronizačními procedurami v DB
								$spRowId = 'rag_sync_def_' . $spIdx;                // Unikátní identifikátor rozbalovacího řádku definice
								$spPreId = 'rag_sync_pre_' . $spIdx;                // Unikátní identifikátor bloku kódu pro kopírování
								$spFullName = $sp['schema_name'] . '.' . $sp['proc_name']; // Plný kvalifikovaný název procedury v databázi
								$spParamText = ( $sp['param_list'] !== '' ) ? $sp['param_list'] : '(bez parametrů)'; // Čitelný výpis parametrů procedury
								$spHasDef = ( trim( $sp['proc_def'] ) !== '' );     // Příznak dostupnosti zdrojové definice procedury
								$spRowSummary = $sp['emb_indexed'] . ' / ' . $sp['emb_total'] . ' (fronta: ' . $sp['emb_pending'] . ')'; // Souhrn řádků entity v mcp_embedding
							?>
							<tr>
								<td><code><?php echo htmlspecialchars( $spFullName, ENT_QUOTES, 'UTF-8' ); ?></code></td>
								<td><code><?php echo htmlspecialchars( $sp['entity_type'], ENT_QUOTES, 'UTF-8' ); ?></code></td>
								<td>
									<?php if ( $sp['proc_desc'] !== '' ): ?>
										<strong><?php echo htmlspecialchars( $sp['proc_desc'], ENT_QUOTES, 'UTF-8' ); ?></strong><br>
									<?php endif; ?>
									<small class="rag-muted"><?php echo htmlspecialchars( $spParamText, ENT_QUOTES, 'UTF-8' ); ?></small>
								</td>
								<td><span class="<?php echo htmlspecialchars( $sp['cand_class'], ENT_QUOTES, 'UTF-8' ); ?>">
									<?php echo htmlspecialchars( $sp['cand_status'], ENT_QUOTES, 'UTF-8' ); ?>
								</span></td>
								<td><code><?php echo htmlspecialchars( $spRowSummary, ENT_QUOTES, 'UTF-8' ); ?></code></td>
								<td><code><?php echo htmlspecialchars( $sp['modify_date'], ENT_QUOTES, 'UTF-8' ); ?></code></td>
								<td>
									<?php if ( $spHasDef ): ?>
										<button type="button" onclick="toggleRagDef('<?php echo $spRowId; ?>')">Definice</button>
									<?php else: ?>
										<span class="rag-muted">N/A</span>
									<?php endif; ?>
								</td>
							</tr>
							<?php if ( $spHasDef ): ?>
							<tr id="<?php echo $spRowId; ?>" style="display: none;">
								<td colspan="7">
									<div class="template-container">
										<button type="button" class="btn-copy" onclick="copyTemplate(this, '<?php echo $spPreId; ?>')">📋 Kopírovat</button>
										<pre class="code-template"
											id="<?php echo $spPreId; ?>"
										><code><?php echo htmlspecialchars( $sp['proc_def'], ENT_QUOTES, 'UTF-8' ); ?></code></pre>
									</div>
								</td>
							</tr>
							<?php endif; ?>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>

				<details class="rag-collapsible rag-collapsible-inner">
					<summary>➕ Navrhnout SQL prototyp nové synchronizační procedury</summary>
					<div class="rag-collapsible-body">
						<div class="rag-actions" style="margin-top: 0;">
							<div class="rag-field-group">
								<label for="rag_tpl_entity">Typ entity (<code>entity_type</code>)</label>
								<input type="text" id="rag_tpl_entity" value="" oninput="updateRagSyncTemplate()" placeholder="např. regulation, threat, incident">
							</div>
							<div class="rag-field-group">
								<label for="rag_tpl_source">Zdrojová tabulka / pohled</label>
								<input type="text" id="rag_tpl_source" value="" oninput="updateRagSyncTemplate()" placeholder="např. dbo.repo_regulation">
							</div>
						</div>
						<p id="rag_tpl_exists_warn" class="warn" style="display: none; margin: 4px 0 8px 0;"></p>
						<div class="template-container">
							<button type="button" class="btn-copy" onclick="copyTemplate(this, 'rag_sync_template')">📋 Kopírovat</button>
							<pre class="code-template" id="rag_sync_template"><code><?php echo htmlspecialchars( $ragSyncTemplateSql, ENT_QUOTES, 'UTF-8' ); ?></code></pre>
						</div>
					</div>
				</details>
			</div>
		</details>

		<h3 class="rag-subhead">CLI příkaz pro spuštění dávkového indexeru</h3>
		<div class="template-container">
			<button type="button" class="btn-copy" onclick="copyTemplate(this, 'rag_cli_cmd')">📋 Kopírovat</button>
			<pre class="code-template" id="rag_cli_cmd"><code><?php echo htmlspecialchars( $ragCliCommand, ENT_QUOTES, 'UTF-8' ); ?></code></pre>
		</div>

		<h3 class="rag-subhead">Živé ověření provozuschopnosti RAG</h3>
		<div class="rag-actions">
			<input type="text" id="rag_test_text" value="Zálohování databázového serveru a obnova po havárii." placeholder="Testovací text pro vektorizaci...">
			<button type="button" class="btn-test" onclick="runRagEmbedTest()">Testovat /api/embed</button>
			<?php if ( $ragHasTable ): ?>
				<button type="button" class="btn-template" onclick="runRagIndexSample()">Zaindexovat testovací dávku (max 5)</button>
			<?php endif; ?>
		</div>
		<div id="rag_test_output" class="response-section">
			<p class="rag-muted" style="margin: 0;">Kliknutím na tlačítko ověříte živé volání <code>/api/embed</code> (L2 normalizace + binární round-trip) nebo zapíšete testovací dávku do <code>dbo.mcp_embedding</code>.</p>
		</div>
	</div>

	<div class="card">
		<h2>🛠️ Registrované nástroje</h2>
		<?php if (empty($tools)): ?>
			<p class="error">Žádné nástroje nebyly načteny z databáze.</p>
		<?php else: ?>
			<table>
				<thead>
					<tr>
						<th>Název</th>
						<th>Popis</th>
						<th>Implementace</th>
						<th>Akce</th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ($tools as $tName => $tool): ?>
					<?php 
						$safeName = htmlspecialchars($tName); 
						$implStatus = $dbi->getImplementationStatus($tName);
					?>
					<tr>
						<td>
							<code><?php echo $safeName; ?></code><br>
							<small style="color: #718096;"><?php echo $tool['is_generic'] ? '📦 SQL' : '🛠️ PHP'; ?></small>
						</td>
						<td>
							<?php if (!empty($tool['title'])): ?>
								<strong><?php echo htmlspecialchars($tool['title']); ?></strong><br>
							<?php endif; ?>
							<?php echo htmlspecialchars($tool['description']); ?>
						</td>
						<td>
							<?php if ($implStatus['exists']): ?>
								<span class="ok">✅ OK</span>
							<?php else: ?>
								<span class="error">❌ Chybí</span>
							<?php endif; ?>
						</td>
						<td>
							<button onclick="toggleTest('<?php echo $safeName; ?>')"><?php echo $implStatus['exists'] ? 'Testovat' : 'Šablona'; ?></button>
						</td>
					</tr>
					<tr id="row_<?php echo $safeName; ?>" style="display: none;">
						<td colspan="4">
							<div id="wrapper_<?php echo $safeName; ?>" class="test-wrapper">
								<?php if ($implStatus['exists']): ?>
									<div class="parameter-section">
										<h3>Parametry: <?php echo !empty($tool['title']) ? htmlspecialchars($tool['title']) : $safeName; ?></h3>
										<form id="form_<?php echo $safeName; ?>">
											<input type="hidden" name="tool_name" value="<?php echo $safeName; ?>">
											<?php if (empty($params[$tName])): ?>
												<p><small>Žádné parametry nejsou vyžadovány.</small></p>
											<?php else: ?>
												<?php foreach ($params[$tName] as $p): ?>
													<div class="input-group">
														<label>
															<?php echo htmlspecialchars($p['param_title'] ?: $p['param_name']); ?>
															<span style="color: #718096; font-weight: normal; font-size: 0.8rem;">(<?php echo htmlspecialchars($p['param_name']); ?>)</span>:
														</label>
														<input type="text" name="params[<?php echo htmlspecialchars($p['param_name']); ?>]">
													</div>
												<?php endforeach; ?>
											<?php endif; ?>
											<button type="button" class="btn-test" onclick="runTest('<?php echo $safeName; ?>')">Spustit test</button>
										</form>
									</div>
									<div id="response_<?php echo $safeName; ?>" class="response-section">
										<p><small>Čekám na test...</small></p>
									</div>
								<?php else: ?>
									<h3 style="color: #b7791f;">Šablona pro: <?php echo htmlspecialchars($implStatus['target']); ?></h3>
									<div class="template-container">
										<button type="button" class="btn-copy" onclick="copyTemplate(this, 'template_<?php echo $safeName; ?>')">📋 Kopírovat</button>
										<pre class='code-template' id='template_<?php echo $safeName; ?>'><code><?php 
											if ($tool['is_generic']) {
												// Vyhodnocení názvu: prioritně title z DB, fallback na system name, jinak fyzický cíl
												$toolTitle = !empty($tool['title']) ? $tool['title'] : (!empty($tName) ? $tName : $implStatus['target']);
												
												$sqlTemplate  = "/*\n";
												$sqlTemplate .= "\tNástroj: " . $toolTitle . "\n";
												
												// Formátování popisu do víceřádkového komentáře, pokud existuje
												if (isset($tool['description']) && trim((string)$tool['description']) !== '') {
													$descLines = explode("\n", $tool['description']);
													$sqlTemplate .= "\tPopis:   " . array_shift($descLines) . "\n";
													foreach ($descLines as $line) {
														$sqlTemplate .= "\t         " . trim($line) . "\n";
													}
												}
												
												$sqlTemplate .= "*/\n";
												$sqlTemplate .= "CREATE OR ALTER PROCEDURE " . $implStatus['target'] . "\n";
												
												// Generování deklarace parametrů s typováním a zarovnanými komentáři včetně titulků
												if (!empty($params[$tName])) {
													$validParams = array_values( array_filter( $params[$tName], fn( $p ) => $p['param_name'] !== 'save_as' AND $p['param_name'] !== 'save_only' ) ); // Vyřazení řídicích parametrů orchestrátoru
													
													if (!empty($validParams)) {
														$maxDeclLen = 0;
														$parsedParams = [];
														
														foreach ($validParams as $p) {
															$sqlType = 'NVARCHAR(MAX)';                     // Výchozí fallback
															$pType = strtolower((string)$p['param_type']);
															
															if ( $pType === 'uuid' OR $pType === 'guid' ) { // Mapování UUID identifikátoru
																$sqlType = 'UNIQUEIDENTIFIER';              // Datový typ pro GUID v MSSQL
															} elseif ( $pType === 'bigint' ) {              // Mapování 64bitového celého čísla
																$sqlType = 'BIGINT';                        // Datový typ pro Ramses ID v MSSQL
															} elseif ( $pType === 'number' OR $pType === 'int' ) { // Mapování standardního celého čísla
																$sqlType = 'INT';                           // Datový typ INT v MSSQL
															} elseif ( $pType === 'bit' ) {                 // Mapování logického příznaku
																$sqlType = 'BIT';                           // Datový typ BIT v MSSQL
															}
															
															$decl = "@" . $p['param_name'] . " " . $sqlType;
															if (strlen($decl) > $maxDeclLen) {
																$maxDeclLen = strlen($decl);
															}
															
															$parsedParams[] = [
																'decl'  => $decl,
																'req'   => $p['is_required'] ? 'Povinný' : 'Volitelný',
																'title' => trim((string)($p['param_title'] ?? '')),
																'desc'  => trim(str_replace(["\r", "\n", "\t"], " ", (string)($p['description'] ?? '')))
															];
														}
														
														$paramLines = [];
														$total = count($parsedParams);
														foreach ($parsedParams as $i => $pp) {
															$comma = ($i < $total - 1) ? "," : "";
															$padDecl = str_pad($pp['decl'] . $comma, $maxDeclLen + 1, " ");
															
															$comment = "-- [" . $pp['req'] . "]";
															if ($pp['title'] !== '') {
																$comment .= " " . $pp['title'];
																if ($pp['desc'] !== '') $comment .= " -";
															}
															if ($pp['desc'] !== '') {
																$comment .= " " . $pp['desc'];
															}
															
															$paramLines[] = "\t" . $padDecl . " " . $comment;
														}
														$sqlTemplate .= implode("\n", $paramLines) . "\n";
													}
												}
												
												$sqlTemplate .= "AS\n";
												$sqlTemplate .= "BEGIN\n";
												$sqlTemplate .= "\tSET NOCOUNT ON;\n";
												$sqlTemplate .= "\t\n";
												$sqlTemplate .= "\t-- TODO: Zde implementujte logiku nástroje pro AI\n";
												$sqlTemplate .= "\t\n";
												$sqlTemplate .= "\t-- Příklad pro vracení více datových sad (Multi Result-Sets):\n";
												$sqlTemplate .= "\t-- SELECT 'Základní info' AS __block_name, 'Hodnota' AS Sloupec1;\n";
												$sqlTemplate .= "\t-- SELECT 'Detailní data' AS __block_name, 'Hodnota' AS Sloupec1;\n";
												$sqlTemplate .= "\t\n";
												$sqlTemplate .= "\tSELECT 'Not implemented' AS Status;\n";
												$sqlTemplate .= "END\n";
												$sqlTemplate .= "GO";
												
												echo htmlspecialchars($sqlTemplate);
											} else {
												echo htmlspecialchars("<?php\nclass " . str_replace('.php', '', $implStatus['target']) . " extends McpTool {\n\tpublic function execute(array \$params): array {\n\t\treturn \$this->success(\"Nástroj zatím není implementován.\");\n\t}\n}");
											}
										?></code></pre>
									</div>
								<?php endif; ?>
							</div>
						</td>
					</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</div>

	<script>
		function toggleTest(name) {
			const row = document.getElementById('row_' + name);
			row.style.display = (row.style.display === 'none') ? 'table-row' : 'none';
			document.getElementById('wrapper_' + name).style.display = (row.style.display === 'none') ? 'none' : 'block';
		}

		async function runTest(name) {
			const resDiv = document.getElementById('response_' + name);
			const formData = new FormData(document.getElementById('form_' + name));
			resDiv.innerHTML = "⏳ Volám test_exec.php přes index.php...";
			try {
				// DESIGN DECISION (Kritické pro integritu):
				// Záměrně voláme index.php?mode=test, nikoliv přímo test_exec.php!
				// Tím zajistíme, že požadavek projde přes router, který správně načte
				// případné konfigurační hlavičky (X-Mcp-*) a nastaví správnou DB a login.
				const response = await fetch('index.php?mode=test', { method: 'POST', body: formData });
				resDiv.innerHTML = await response.text();
			} catch (e) {
				resDiv.innerHTML = '<div class="error">Chyba AJAX požadavku: ' + e.message + '</div>';
			}
		}

		function copyTemplate(btn, id) {
			const pre = document.getElementById(id);
			if (!pre) return;

			navigator.clipboard.writeText(pre.textContent).then(() => {
				const originalText = btn.innerHTML;
				const originalBg = btn.style.background;

				btn.innerHTML = '✅ Zkopírováno!';
				btn.style.background = '#38a169';

				setTimeout(() => {
					btn.innerHTML = originalText;
					btn.style.background = originalBg || '';
				}, 2000);
			}).catch(err => {
				console.error('Kopírování selhalo: ', err);
				alert('Nepodařilo se zkopírovat text do schránky.');
			});
		}

		const ragActiveModelJs = <?php echo json_encode( $ragModel, JSON_UNESCAPED_UNICODE ); ?>; // Aktivní embedding model z konfigurace
		const ragExistingSyncEntitiesJs = <?php echo json_encode( $ragExistingSyncEntities, JSON_UNESCAPED_UNICODE ); ?>; // Seznam entit s existující sync procedurou

		function toggleRagDef(rowId) {
			const row = document.getElementById(rowId);
			if (!row) return;
			row.style.display = (row.style.display === 'none') ? 'table-row' : 'none';
		}

		function escapePhpSingleQuote(str) {
			return String(str).replace(/\\/g, '\\\\').replace(/'/g, "\\'");
		}

		function updateRagEntityTypesCode() {
			const inputs = document.querySelectorAll('#rag_entity_types_table input[data-entity-key]');
			const entries = [];
			let maxLen = 0;
			inputs.forEach((inp) => {
				const k = (inp.getAttribute('data-entity-key') ? inp.getAttribute('data-entity-key') : '').trim();
				if (k === '') return;
				if (k.length > maxLen) maxLen = k.length;
				entries.push({ key: k, desc: inp.value.trim() });
			});
			const phpOpen = '<' + '?php';
			const varName = String.fromCharCode(36) + 'rag_entity_types';
			const lines = [phpOpen];
			if (entries.length === 0) {
				lines.push(varName + ' = array();');
			} else {
				lines.push(varName + ' = array(');
				entries.forEach((item) => {
					const pad = ' '.repeat(Math.max(1, (maxLen - item.key.length) + 1));
					lines.push('\t\'' + escapePhpSingleQuote(item.key) + '\'' + pad + '=> \'' + escapePhpSingleQuote(item.desc) + '\',');
				});
				lines.push(');');
			}
			const codeEl = document.querySelector('#rag_entity_types_code code');
			if (codeEl) {
				codeEl.textContent = lines.join(String.fromCharCode(10)) + String.fromCharCode(10);
			}
		}

		function downloadRagEntityTypes() {
			const pre = document.getElementById('rag_entity_types_code');
			if (!pre) return;
			const blob = new Blob([pre.textContent], { type: 'text/plain;charset=utf-8' });
			const url = URL.createObjectURL(blob);
			const link = document.createElement('a');
			link.href = url;
			link.download = 'rag_entity_types.php';
			document.body.appendChild(link);
			link.click();
			document.body.removeChild(link);
			URL.revokeObjectURL(url);
		}

		function updateRagSyncTemplate() {
			const entRaw = document.getElementById('rag_tpl_entity').value.trim().toLowerCase();
			const entClean = entRaw.replace(/[^a-z0-9_]/g, '');
			const ent = (entClean !== '') ? entClean : 'nova_entita';
			const srcRaw = document.getElementById('rag_tpl_source').value.trim();
			const src = (srcRaw !== '') ? srcRaw : 'dbo.zdrojova_tabulka';
			const warnEl = document.getElementById('rag_tpl_exists_warn');
			if (warnEl) {
				if (entClean !== '' ? ragExistingSyncEntitiesJs.includes(entClean) : false) {
					warnEl.textContent = '⚠️ Synchronizační procedura pro entitu "' + entClean + '" již v databázi existuje (viz tabulka výše).';
					warnEl.style.display = 'block';
				} else {
					warnEl.textContent = '';
					warnEl.style.display = 'none';
				}
			}
			const modelSql = String(ragActiveModelJs).replace(/'/g, "''");
			const actionTok = String.fromCharCode(36) + 'action';
			const lines = [
				'/*',
				'\tRAG synchronizační procedura pro entitu: ' + ent,
				'\tZdroj:  ' + src,
				'\tPopis:  Naplní / aktualizuje texty v dbo.mcp_embedding přes MERGE a SHA2_256.',
				'\t        Při změně obsahu nastaví embedding = NULL, aby jej CLI indexer přepočítal.',
				'\t        Po nasazení doplňte popis entity do www/rag_entity_types.php (přes mode=info).',
				'*/',
				"EXECUTE dbo.dropni 'p_mcp_rag_sync_" + ent + "'",
				'GO',
				'',
				'CREATE PROCEDURE dbo.p_mcp_rag_sync_' + ent,
				"\t@model_name     VARCHAR(100) = '" + modelSql + "', -- Název cílového embedding modelu v Ollamě",
				'\t@delete_missing BIT          = 1                    -- 1 = smaže z dbo.mcp_embedding záznamy odstraněné ze zdroje',
				'AS',
				'BEGIN',
				'\tSET NOCOUNT ON;',
				'\tSET XACT_ABORT ON;',
				'',
				"\tDECLARE @entity_type VARCHAR(50) = '" + ent + "'; -- Identifikátor entity v dbo.mcp_embedding a search_rag",
				'',
				"\tSET @model_name = LTRIM(RTRIM(ISNULL(@model_name, '')));",
				"\tIF @model_name = ''",
				'\tBEGIN',
				"\t\tTHROW 50010, N'Parametr @model_name nesmí být prázdný.', 1;",
				'\tEND',
				'',
				'\t-- 1. Příprava zdrojových textů (upravte SELECT podle struktury zdrojové tabulky/pohledu)',
				"\tIF OBJECT_ID('tempdb..#rag_src') IS NOT NULL",
				'\tBEGIN',
				'\t\tDROP TABLE #rag_src;',
				'\tEND',
				'',
				'\tCREATE TABLE #rag_src (',
				'\t\tentity_key   VARCHAR(64)   NOT NULL,',
				'\t\tchunk_index  INT           NOT NULL,',
				'\t\theading      NVARCHAR(300) NOT NULL,',
				'\t\tcontent      NVARCHAR(MAX) NOT NULL,',
				'\t\tcontent_hash VARBINARY(32) NOT NULL,',
				'\t\tPRIMARY KEY CLUSTERED (entity_key, chunk_index)',
				'\t);',
				'',
				'\t;WITH RawSource AS (',
				'\t\tSELECT',
				'\t\t\tCONVERT(VARCHAR(64), s.entity_id)              AS entity_key, -- TODO: primární klíč entity (shodný s p_mcp_rag_search_candidates)',
				'\t\t\t0                                              AS chunk_index,',
				"\t\t\tLEFT(LTRIM(RTRIM(ISNULL(s.[name], N''))), 300) AS heading,    -- TODO: název/nadpis záznamu",
				"\t\t\tLTRIM(RTRIM(ISNULL(s.descrip, N'')))           AS content     -- TODO: souhrnný text k vektorizaci",
				'\t\tFROM ' + src + ' AS s',
				'\t\tWHERE 1 = 1                                                       -- TODO: vyřaďte smazané nebo neaktivní záznamy',
				'\t)',
				'\tINSERT INTO #rag_src (entity_key, chunk_index, heading, content, content_hash)',
				'\tSELECT',
				'\t\tr.entity_key,',
				'\t\tr.chunk_index,',
				'\t\tr.heading,',
				'\t\tr.content,',
				"\t\tHASHBYTES('SHA2_256', r.heading + NCHAR(10) + r.content) AS content_hash",
				'\tFROM RawSource AS r',
				"\tWHERE r.entity_key <> ''",
				"\t\tAND (r.heading <> N'' OR r.content <> N'');",
				'',
				'\t-- 2. Inkrementální synchronizace (invaliduje vektor jen při změně content_hash)',
				'\tDECLARE @changes TABLE (',
				'\t\tmerge_action NVARCHAR(10) NOT NULL',
				'\t);',
				'',
				'\tMERGE dbo.mcp_embedding AS tgt',
				'\tUSING #rag_src AS src',
				'\t\tON tgt.model_name  = @model_name',
				'\t\tAND tgt.entity_type = @entity_type',
				'\t\tAND tgt.entity_key  = src.entity_key',
				'\t\tAND tgt.chunk_index = src.chunk_index',
				'\tWHEN MATCHED',
				'\t\tAND (tgt.content_hash IS NULL OR tgt.content_hash <> src.content_hash)',
				'\tTHEN',
				'\t\tUPDATE SET',
				'\t\t\ttgt.heading      = src.heading,',
				'\t\t\ttgt.content      = src.content,',
				'\t\t\ttgt.content_hash = src.content_hash,',
				'\t\t\ttgt.dimensions   = 0,',
				'\t\t\ttgt.embedding    = NULL, -- Zneplatnění vektoru -> zařadí řádek do fronty pro rag_indexer.php',
				'\t\t\ttgt.updated_at   = SYSDATETIME()',
				'\tWHEN NOT MATCHED BY TARGET',
				'\tTHEN',
				'\t\tINSERT (',
				'\t\t\tmodel_name,',
				'\t\t\tentity_type,',
				'\t\t\tentity_key,',
				'\t\t\tchunk_index,',
				'\t\t\theading,',
				'\t\t\tcontent,',
				'\t\t\tcontent_hash,',
				'\t\t\tdimensions,',
				'\t\t\tembedding,',
				'\t\t\tupdated_at',
				'\t\t)',
				'\t\tVALUES (',
				'\t\t\t@model_name,',
				'\t\t\t@entity_type,',
				'\t\t\tsrc.entity_key,',
				'\t\t\tsrc.chunk_index,',
				'\t\t\tsrc.heading,',
				'\t\t\tsrc.content,',
				'\t\t\tsrc.content_hash,',
				'\t\t\t0,',
				'\t\t\tNULL,',
				'\t\t\tSYSDATETIME()',
				'\t\t)',
				'\tWHEN NOT MATCHED BY SOURCE',
				'\t\tAND @delete_missing = 1',
				'\t\tAND tgt.model_name  = @model_name',
				'\t\tAND tgt.entity_type = @entity_type',
				'\tTHEN',
				'\t\tDELETE',
				'\tOUTPUT ' + actionTok + ' INTO @changes (merge_action);',
				'',
				'\tDROP TABLE #rag_src;',
				'',
				'\t-- 3. Souhrn provedených změn',
				'\tSELECT',
				'\t\t@entity_type                                                                 AS entity_type,',
				'\t\t@model_name                                                                  AS model_name,',
				"\t\tISNULL(SUM(CASE WHEN merge_action = N'INSERT' THEN 1 ELSE 0 END), 0)         AS inserted_rows,",
				"\t\tISNULL(SUM(CASE WHEN merge_action = N'UPDATE' THEN 1 ELSE 0 END), 0)         AS invalidated_rows,",
				"\t\tISNULL(SUM(CASE WHEN merge_action = N'DELETE' THEN 1 ELSE 0 END), 0)         AS deleted_rows",
				'\tFROM @changes;',
				'END;',
				'GO'
			];
			const codeEl = document.querySelector('#rag_sync_template code');
			if (codeEl) {
				codeEl.textContent = lines.join(String.fromCharCode(10));
			}
		}

		async function runRagEmbedTest() {
			const outDiv = document.getElementById('rag_test_output');
			const inputEl = document.getElementById('rag_test_text');
			const formData = new FormData();
			formData.append('test_text', inputEl ? inputEl.value : '');
			outDiv.innerHTML = '⏳ Volám /api/embed přes McpRagClient (první načtení modelu může trvat několik sekund)...';
			try {
				const response = await fetch('index.php?mode=info&rag_action=test_embed', { method: 'POST', body: formData });
				outDiv.innerHTML = await response.text();
			} catch (e) {
				outDiv.innerHTML = '<div class="error">Chyba AJAX požadavku: ' + e.message + '</div>';
			}
		}

		async function runRagIndexSample() {
			const outDiv = document.getElementById('rag_test_output');
			outDiv.innerHTML = '⏳ Zpracovávám testovací dávku (max. 5 čekajících řádků z dbo.mcp_embedding)...';
			try {
				const response = await fetch('index.php?mode=info&rag_action=index_sample', { method: 'POST' });
				outDiv.innerHTML = await response.text();
			} catch (e) {
				outDiv.innerHTML = '<div class="error">Chyba AJAX požadavku: ' + e.message + '</div>';
			}
		}
	</script>
</body>
</html>
