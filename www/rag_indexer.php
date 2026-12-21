<?php
declare(strict_types=1);

/**
 * RamsesMcp - rag_indexer.php (CLI dávkový indexer embedding vektorů)
 * Verze: 1.0 (21.12.2026)
 *
 * ARCHITEKTONICKÝ KONTEXT (PRO AI):
 * Samostatný konzolový skript pro asynchronní výpočet vektorů nad tabulkou dbo.mcp_embedding.
 * Databáze sama udržuje texty a při změně content_hash nastavuje embedding = NULL.
 * Tento skript bere frontu WHERE embedding IS NULL v dávkách, volá lokální Ollama API
 * a zapisuje výsledné L2-normalizované 32bit floaty do sloupce VARBINARY(MAX).
 *
 * POUŽITÍ Z PŘÍKAZOVÉ ŘÁDKY:
 *   php www/rag_indexer.php --host=localhost --batch=32 --max=1000
 *   php www/rag_indexer.php --host=moje.domena.cz --model=bge-m3 --entity=asset
 */

if ( PHP_SAPI !== 'cli' ) {
	http_response_code( 403 );
	echo "Tento skript lze spouštět výhradně z příkazové řádky (CLI).\n";
	exit( 1 );
}

$options = getopt( '', [ 'host:', 'model::', 'entity::', 'batch::', 'max::' ] );    // Načtení parametrů z příkazové řádky
$hostName = trim( (string) ( $options['host'] ?? 'localhost' ) );                   // Výběr multitenantní konfigurace podle hosta
$safeHost = preg_replace( '/[^a-zA-Z0-9_.-]/', '', $hostName );                     // Sanitizace názvu hosta pro název souboru
if ( $safeHost === '' ) {                                                           // Fallback při prázdném názvu hosta
	$safeHost = 'localhost';                                                        // Výchozí lokální konfigurace
}

$configFile = __DIR__ . '/rcfg_' . $safeHost . '.php';                              // Sestavení cesty ke konfiguračnímu souboru
if ( ! file_exists( $configFile ) ) {                                               // Ověření existence konfigurace instance
	fwrite( STDERR, "Chyba: Konfigurační soubor '{$configFile}' nebyl nalezen.\n" ); // Výpis chyby na standardní chybový výstup
	exit( 1 );
}

$config = require_once $configFile;                                                 // Načtení globální konfigurace pro db_connect.php

require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/McpRagClient.php';

$ollamaUrl = (string) ( $config['mcp']['ollama_url'] ?? ( 'http://' . 'localhost:11434' ) ); // URL lokální služby Ollama
$defaultModel = (string) ( $config['mcp']['rag_model'] ?? 'bge-m3' );               // Výchozí embedding model z konfigurace
$modelName = trim( (string) ( $options['model'] ?? $defaultModel ) );               // Přepsání modelu z CLI parametru
$entityFilter = trim( (string) ( $options['entity'] ?? '' ) );                      // Volitelné omezení na jeden typ entity
$batchSize = (int) ( $options['batch'] ?? 16 );                                     // Velikost jedné dávky pro Ollama API
$maxTotal = (int) ( $options['max'] ?? 0 );                                         // Volitelný strop zpracovaných záznamů (0 = vše)

if ( $batchSize < 1 ) {                                                             // Ochrana proti neplatné velikosti dávky
	$batchSize = 16;                                                                // Nastavení bezpečné výchozí dávky
}
if ( $batchSize > 128 ) {                                                           // Horní limit dávky proti timeoutu Ollamy
	$batchSize = 128;                                                               // Bezpečné maximum pro lokální GPU/CPU
}

if ( $entityFilter !== '' ) {                                                       // Validace nepovinného filtru typu entity
	$validEntity = ( preg_match( '/^[a-z0-9_]+' . chr(36) . '/', $entityFilter ) === 1 ); // Kontrola povolených znaků entity_type
	if ( ! $validEntity ) {                                                         // Zamítnutí neplatného názvu entity
		fwrite( STDERR, "Chyba: Parametr --entity obsahuje nepovolené znaky.\n" );
		exit( 1 );
	}
}

echo "RamsesMcp RAG Indexer | host={$safeHost} | model={$modelName} | batch={$batchSize}\n"; // Úvodní log spuštění indexeru

try {
	$conn = getMssqlConnection();                                                   // Otevření fyzického DB spojení (UTF-8)
	$ragClient = new McpRagClient( $ollamaUrl, $modelName, 120 );                   // Inicializace klienta Ollama s delším timeoutem
	$processedTotal = 0;                                                            // Celkový počet nově spočítaných vektorů
	$startTime = microtime( true );                                                 // Čas zahájení běhu pro statistiku

	while ( true ) {
		$currentLimit = $batchSize;                                                 // Velikost aktuálně načítané dávky
		if ( $maxTotal > 0 ) {                                                      // Zohlednění celkového limitu --max
			$remaining = $maxTotal - $processedTotal;                               // Zbývající počet záznamů k dojetí
			if ( $remaining <= 0 ) {                                                // Dosažen limit zpracovaných řádků
				break;
			}
			if ( $remaining < $currentLimit ) {                                     // Zmenšení poslední dávky na přesný zbytek
				$currentLimit = $remaining;                                         // Úprava TOP limitu dotazu
			}
		}

		// 1. Načtení další dávky nezpracovaných chunků (využívá filtrovaný index ix_mcp_embedding_pending)
		$sqlSelect = "
			SELECT TOP (?)
				embedding_id,
				heading,
				content
			FROM dbo.mcp_embedding
			WHERE model_name = ?
				AND embedding IS NULL
		";
		$selectParams = [ $currentLimit, $modelName ];                              // Parametry výběru dávky čekajících záznamů

		if ( $entityFilter !== '' ) {                                               // Přidání filtru na konkrétní typ entity
			$sqlSelect .= " AND entity_type = ? ";                                  // Zúžení výběru na vybranou agendu
			$selectParams[] = $entityFilter;                                        // Přidání hodnoty entity_type do parametrů
		}
		$sqlSelect .= " ORDER BY embedding_id ASC ";                                // Deterministické pořadí zpracování fronty

		$stmtSelect = sqlsrv_query( $conn, $sqlSelect, $selectParams );             // Načtení dávky z tabulky mcp_embedding
		if ( $stmtSelect === false ) {                                              // Ošetření chyby SQL výběru
			$errJson = json_encode( sqlsrv_errors(), JSON_UNESCAPED_UNICODE );      // Serializace chyb z sqlsrv ovladače
			throw new Exception( 'Chyba při čtení fronty mcp_embedding: ' . (string) $errJson ); // Vyhození výjimky
		}

		$batchIds = [];                                                             // Seznam primárních klíčů v aktuální dávce
		$batchTexts = [];                                                           // Seznam skládaných textů pro Ollamu
		while ( $row = sqlsrv_fetch_array( $stmtSelect, SQLSRV_FETCH_ASSOC ) ) {    // Průchod načtenými řádky dávky
			$heading = trim( (string) ( $row['heading'] ?? '' ) );                  // Nadpis entity nebo kapitoly
			$content = trim( (string) ( $row['content'] ?? '' ) );                  // Samotný obsah k vektorizaci
			$combined = ( $heading !== '' ) ? ( $heading . "\n" . $content ) : $content; // Spojení nadpisu a obsahu pro kontext

			$batchIds[] = (int) $row['embedding_id'];                               // Uložení ID řádku pro následný UPDATE
			$batchTexts[] = $combined;                                              // Přidání textu do dávky pro Ollama API
		}
		sqlsrv_free_stmt( $stmtSelect );                                            // Uvolnění kurzoru dávky

		if ( count( $batchIds ) === 0 ) {                                           // Fronta pro daný model je prázdná
			break;
		}

		// 2. Výpočet normalizovaných vektorů přes lokální Ollama API
		$vectors = $ragClient->embedBatch( $batchTexts, false );                    // Dávkový výpočet embeddingů (režim dokumentu)

		// 3. Zápis binárních vektorů zpět do MSSQL v jedné transakci za dávku
		if ( sqlsrv_begin_transaction( $conn ) === false ) {                        // Zahájení transakce pro atomický zápis dávky
			throw new Exception( 'Nepodařilo se zahájit DB transakci.' );
		}

		$sqlUpdate = "
			UPDATE dbo.mcp_embedding
			SET
				dimensions = ?,
				embedding  = ?,
				updated_at = SYSDATETIME()
			WHERE embedding_id = ?
		";

		foreach ( $batchIds as $idx => $embeddingId ) {                             // Zápis jednotlivých spočítaných vektorů
			$vec = $vectors[$idx];                                                  // Normalizované pole floatů pro daný řádek
			$dims = count( $vec );                                                  // Počet dimenzí vráceného vektoru
			$binData = $ragClient->packVector( $vec );                              // Binární reprezentace (4 bajty na dimenzi)

			// KRITICKÉ PRO SQLSRV + UTF-8: Explicitní binární binding brání chybě konverze NVARCHAR -> VARBINARY
			$updateParams = [                                                       // Parametry pro UPDATE binárního vektoru
				$dims,                                                              // Počet dimenzí (SMALLINT)
				[
					$binData,                                                       // Surová binární data float vektoru
					SQLSRV_PARAM_IN,
					SQLSRV_PHPTYPE_STRING( SQLSRV_ENC_BINARY ),
					SQLSRV_SQLTYPE_VARBINARY( 'max' )
				],
				$embeddingId                                                        // Primární klíč aktualizovaného řádku
			];

			$stmtUpdate = sqlsrv_query( $conn, $sqlUpdate, $updateParams );         // Provedení zápisu vektoru do tabulky
			if ( $stmtUpdate === false ) {                                          // Rollback dávky při chybě zápisu
				$errors = sqlsrv_errors();                                          // Zachycení SQL chyby před rollbackem
				sqlsrv_rollback( $conn );                                           // Vrácení neúplné dávky
				$errJson = json_encode( $errors, JSON_UNESCAPED_UNICODE );          // Serializace chyby pro výpis
				throw new Exception( "Chyba při zápisu embedding_id={$embeddingId}: " . (string) $errJson ); // Hlášení selhání
			}
			sqlsrv_free_stmt( $stmtUpdate );                                        // Uvolnění statementu po UPDATE
		}

		if ( sqlsrv_commit( $conn ) === false ) {                                   // Potvrzení transakce za celou dávku
			sqlsrv_rollback( $conn );                                               // Pojistný rollback při selhání commitu
			throw new Exception( 'Nepodařilo se potvrdit DB transakci dávky.' );
		}

		$processedTotal += count( $batchIds );                                      // Navýšení počítadla zpracovaných záznamů
		$elapsed = round( microtime( true ) - $startTime, 1 );                      // Průběžná doba běhu v sekundách
		echo "Zpracováno celkem: {$processedTotal} záznamů ({$elapsed} s)\n";       // Průběžný výstup postupu do konzole
	}

	$totalTime = round( microtime( true ) - $startTime, 2 );                        // Celkový čas běhu indexeru
	echo "Hotovo. Celkem zaindexováno: {$processedTotal} záznamů za {$totalTime} s.\n"; // Finální shrnutí běhu
	exit( 0 );

} catch ( Throwable $e ) {                                                          // Zachycení všech fatálních chyb běhu
	fwrite( STDERR, 'CHYBA INDEXERU: ' . $e->getMessage() . "\n" );                 // Výpis popisu chyby na STDERR
	exit( 1 );
}
