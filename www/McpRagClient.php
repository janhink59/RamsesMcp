<?php
declare(strict_types=1);

/**
 * RamsesMcp - McpRagClient.php
 * Verze: 1.1 (23.12.2026)
 *
 * ARCHITEKTONICKÝ KONTEXT (PRO AI):
 * Sdílený klient pro výpočet embedding vektorů přes lokální Ollama API (/api/embed)
 * a pro rychlé vektorové operace (L2 normalizace, binární balení do VARBINARY,
 * skalární součin a sloučení žebříčků metodou Reciprocal Rank Fusion).
 *
 * ZMĚNY:
 * 23.12.2026 - Doplněno vyčištění předchozí chyby přes error_clear_last() před /api/embed
 *              a podmíněné překódování systémové chybové zprávy z Windows-1250 do UTF-8.
 *
 * NÁVAZNOSTI:
 * - Používá CLI indexer (rag_indexer.php) i MCP nástroj (tools/mcp_tool_search_rag.php).
 * - Komunikuje přes nativní stream wrapper (shodný VPN-safe přístup jako v info.php).
 */
class McpRagClient {

	/** @var string $ollamaUrl Základní URL serveru Ollama bez koncového lomítka. */
	private string $ollamaUrl;

	/** @var string $modelName Název embedding modelu v Ollamě. */
	private string $modelName;

	/** @var int $timeoutSec Časový limit HTTP požadavku v sekundách. */
	private int $timeoutSec;

	/**
	 * Konstruktor klienta pro embeddingy a RRF.
	 *
	 * @param string $ollamaUrl  Adresa Ollama API
	 * @param string $modelName  Název embedding modelu (např. bge-m3)
	 * @param int    $timeoutSec Timeout spojení v sekundách
	 */
	public function __construct( string $ollamaUrl, string $modelName = 'bge-m3', int $timeoutSec = 60 ) { // Inicializace klienta Ollama API
		$cleanUrl = rtrim( trim( $ollamaUrl ), '/' );                               // Odstranění koncového lomítka z URL
		if ( $cleanUrl === '' ) {                                                   // Výchozí lokální adresa při prázdném vstupu
			$cleanUrl = 'http://' . 'localhost:11434';                              // Výchozí port lokální služby Ollama
		}
		$this->ollamaUrl = $cleanUrl;                                               // Uložení cílové adresy serveru Ollama
		$this->modelName = trim( $modelName );                                      // Uložení názvu požadovaného modelu
		$this->timeoutSec = ( $timeoutSec > 0 ) ? $timeoutSec : 60;                 // Ošetření kladného časového limitu
	}

	/**
	 * Vrací název aktivního embedding modelu.
	 *
	 * @return string
	 */
	public function getModelName(): string {
		return $this->modelName;                                                    // Návrat názvu nakonfigurovaného modelu
	}

	/**
	 * Spočítá L2-normalizovaný embedding vektor pro jeden text.
	 *
	 * @param string $text    Vstupní text k vektorizaci
	 * @param bool   $isQuery True pro vyhledávací dotaz (aplikuje prefix pro mxbai)
	 * @return array
	 * @throws Exception
	 */
	public function embedText( string $text, bool $isQuery = false ): array {       // Výpočet vektoru pro jeden textový řetězec
		$prepared = $this->prepareInputText( $text, $isQuery );                     // Případné doplnění dotazového prefixu modelu
		$batch = $this->embedBatch( [ $prepared ], false );                         // Odeslání jednoprvkové dávky na Ollama API
		if ( ! isset( $batch[0] ) ) {                                               // Kontrola návratu vektoru z modelu
			throw new Exception( 'Ollama API nevrátilo embedding vektor pro zadaný text.' );
		}
		return $batch[0];                                                           // Vrácení L2-normalizovaného pole floatů
	}

	/**
	 * Spočítá L2-normalizované embedding vektory pro dávku textů v jednom HTTP volání.
	 *
	 * @param array $texts   Indexované pole vstupních textů
	 * @param bool  $isQuery True pro vyhledávací dotazy
	 * @return array
	 * @throws Exception
	 */
	public function embedBatch( array $texts, bool $isQuery = false ): array {      // Dávková vektorizace textů přes Ollama API
		if ( count( $texts ) === 0 ) {                                              // Prázdná dávka nevyžaduje HTTP volání
			return [];
		}

		$inputs = [];                                                               // Pole připravených vstupů pro JSON payload
		foreach ( $texts as $rawText ) {                                            // Průchod všemi texty v dávce
			$inputs[] = $this->prepareInputText( (string) $rawText, $isQuery );     // Normalizace textu pro cílový model
		}

		$payload = [                                                                // Sestavení těla požadavku pro /api/embed
			'model' => $this->modelName,                                            // Identifikátor embedding modelu v Ollamě
			'input' => $inputs                                                      // Pole textů pro paralelní vektorizaci
		];

		$jsonFlags = JSON_UNESCAPED_UNICODE + JSON_UNESCAPED_SLASHES;               // Bezpečné JSON příznaky bez svislítka
		$jsonBody = json_encode( $payload, $jsonFlags );                            // Serializace požadavku do UTF-8 JSONu
		if ( $jsonBody === false ) {                                                // Ošetření chyby JSON serializace
			throw new Exception( 'Nepodařilo se serializovat požadavek pro Ollama API.' );
		}

		$context = stream_context_create( [                                         // Konfigurace nativního HTTP streamu (VPN-safe)
			'http' => [
				'method'        => 'POST',
				'header'        => "Content-Type: application/json\r\n",
				'content'       => $jsonBody,                                       // Tělo POST požadavku v JSON formátu
				'timeout'       => $this->timeoutSec,                               // Časový limit pro vygenerování vektorů
				'ignore_errors' => true
			]
		] );

		$endpoint = $this->ollamaUrl . '/api/embed';                                // Cílová adresa nového embedding endpointu
		error_clear_last();                                                         // Vyčištění předchozího varování PHP před HTTP voláním
		$response = @file_get_contents( $endpoint, false, $context );               // Odeslání HTTP požadavku na server Ollama

		if ( $response === false ) {                                                // Ošetření síťové chyby nebo timeoutu
			$lastErr = error_get_last();                                            // Načtení detailu poslední chyby PHP streamu
			$errMsg = is_array( $lastErr ) ? (string) ( $lastErr['message'] ?? 'Neznámá síťová chyba' ) : 'Neznámá síťová chyba'; // Text síťové chyby
			if ( ! mb_check_encoding( $errMsg, 'UTF-8' ) ) {                        // Překódování systémové chyby Windows (CP1250) do UTF-8
				$convertedErr = iconv( 'CP1250', 'UTF-8//IGNORE', $errMsg );        // Konverze chybové zprávy z kódování Windows-1250
				if ( $convertedErr !== false ) {                                    // Ověření úspěšné konverze znakové sady
					$errMsg = $convertedErr;                                        // Použití překódované UTF-8 zprávy
				}
			}
			throw new Exception( "Nelze se připojit k Ollama API ({$endpoint}): {$errMsg}" ); // Vyhození výjimky při selhání spojení
		}

		$httpCode = 200;                                                            // Výchozí stavový kód při úspěšném čtení
		if ( isset( $http_response_header ) AND is_array( $http_response_header ) AND isset( $http_response_header[0] ) ) { // Čtení HTTP hlavičky odpovědi
			if ( preg_match( '#HTTP/[0-9\.]+\s+([0-9]+)#', $http_response_header[0], $matches ) === 1 ) { // Extrakce číselného HTTP kódu
				$httpCode = (int) $matches[1];                                      // Převod HTTP status kódu na celé číslo
			}
		}

		$decoded = json_decode( $response, true );                                  // Parsování JSON odpovědi ze serveru Ollama
		if ( $httpCode !== 200 OR ! is_array( $decoded ) ) {                        // Kontrola stavového kódu a validity JSONu
			$apiErr = is_array( $decoded ) ? (string) ( $decoded['error'] ?? $response ) : $response; // Extrakce chybové hlášky serveru
			throw new Exception( "Ollama API vrátilo chybu HTTP {$httpCode}: {$apiErr}" ); // Hlášení selhání výpočtu embeddingu
		}

		if ( ! isset( $decoded['embeddings'] ) OR ! is_array( $decoded['embeddings'] ) ) { // Ověření přítomnosti pole embeddings
			throw new Exception( 'Odpověď Ollama API neobsahuje očekávané pole embeddings.' );
		}

		$normalizedBatch = [];                                                      // Výsledné pole normalizovaných vektorů
		foreach ( $decoded['embeddings'] as $rawVec ) {                             // Průchod vrácenými vektory z modelu
			if ( ! is_array( $rawVec ) OR count( $rawVec ) === 0 ) {                // Ochrana před poškozeným nebo prázdným vektorem
				throw new Exception( 'Ollama API vrátilo prázdný nebo neplatný vektor.' );
			}
			$normalizedBatch[] = $this->normalizeVector( $rawVec );                 // L2 normalizace pro přímý skalární součin
		}

		if ( count( $normalizedBatch ) !== count( $inputs ) ) {                     // Kontrola shody počtu vstupů a výstupů
			throw new Exception( 'Počet vrácených vektorů z Ollama API neodpovídá velikosti dávky.' );
		}

		return $normalizedBatch;                                                    // Vrácení připravené dávky vektorů
	}

	/**
	 * Doplní model-specifický prefix u vyhledávacího dotazu (např. pro mxbai-embed-large).
	 *
	 * @param string $text    Vstupní text
	 * @param bool   $isQuery Příznak vyhledávacího dotazu
	 * @return string
	 */
	private function prepareInputText( string $text, bool $isQuery ): string {      // Úprava vstupu podle požadavků modelu
		$trimmed = trim( $text );                                                   // Ořez bílých znaků na okrajích
		if ( ! $isQuery ) {                                                         // U indexovaných dokumentů se prefix nepřidává
			return $trimmed;                                                        // Vrácení čistého textu dokumentu
		}
		$lowerModel = strtolower( $this->modelName );                               // Normalizace názvu modelu pro detekci
		if ( str_starts_with( $lowerModel, 'mxbai-embed-large' ) ) {                // Model mxbai vyžaduje anglickou instrukci dotazu
			return 'Represent this sentence for searching relevant passages: ' . $trimmed; // Doplnění doporučeného prefixu
		}
		return $trimmed;                                                            // Modely jako bge-m3 prefix nepotřebují
	}

	/**
	 * Provede L2 normalizaci vektoru na jednotkovou délku.
	 *
	 * @param array $vec Pole čísel (float)
	 * @return array
	 */
	public function normalizeVector( array $vec ): array {                          // Normalizace vektoru na jednotkovou normu
		$sumSq = 0.0;                                                               // Akumulátor součtu čtverců složek
		foreach ( $vec as $val ) {                                                  // Výpočet druhé mocniny euklidovské normy
			$f = (float) $val;                                                      // Přetypování složky na float
			$sumSq += $f * $f;                                                      // Přičtení čtverce hodnoty
		}

		$norm = sqrt( $sumSq );                                                     // Výpočet délky vektoru
		if ( $norm <= 0.0 ) {                                                       // Ochrana proti dělení nulou
			return array_map( 'floatval', $vec );                                   // Vrácení původních float hodnot
		}

		$result = [];                                                               // Výstupní normalizovaný vektor
		foreach ( $vec as $val ) {                                                  // Dělení všech složek délkou vektoru
			$result[] = (float) $val / $norm;                                       // Normalizovaná složka vektoru
		}
		return $result;                                                             // Návrat jednotkového vektoru
	}

	/**
	 * Zabalí pole floatů do kompaktního binárního řetězce (32bit float, 4 B na dimenzi).
	 *
	 * @param array $vec Pole floatů
	 * @return string
	 */
	public function packVector( array $vec ): string {                              // Převod vektoru do binární podoby pro VARBINARY
		return pack( 'f*', ... $vec );                                              // Sbalení 32bitových float hodnot
	}

	/**
	 * Rozbalí binární sloupec VARBINARY zpět na 0-indexované pole floatů.
	 *
	 * @param string $binary Binární řetězec z MSSQL
	 * @return array
	 */
	public function unpackVector( string $binary ): array {                         // Načtení vektoru z binárních bajtů databáze
		if ( $binary === '' ) {                                                     // Ošetření prázdného binárního vstupu
			return [];
		}
		$unpacked = unpack( 'f*', $binary );                                        // Rozbalení 32bitových floatů (1-indexované)
		if ( $unpacked === false ) {                                                // Ošetření chyby při rozbalování
			return [];
		}
		return array_values( $unpacked );                                           // Přečíslování na rychlé 0-indexované pole
	}

	/**
	 * Vypočítá skalární součin dvou L2-normalizovaných vektorů (= kosinová podobnost).
	 *
	 * @param array $vecA První normalizovaný vektor
	 * @param array $vecB Druhý normalizovaný vektor
	 * @return float
	 */
	public function dotProduct( array $vecA, array $vecB ): float {                 // Výpočet kosinové podobnosti dvou vektorů
		$lenA = count( $vecA );                                                     // Délka prvního vektoru
		$lenB = count( $vecB );                                                     // Délka druhého vektoru
		if ( $lenA === 0 OR $lenA !== $lenB ) {                                     // Kontrola shodného počtu dimenzí
			return 0.0;
		}

		$dot = 0.0;                                                                 // Akumulátor skalárního součinu
		for ( $i = 0; $i < $lenA; $i++ ) {                                          // Přímý průchod bez alokace pomocných polí
			$dot += $vecA[$i] * $vecB[$i];                                          // Přičtení součinu odpovídajících složek
		}
		return $dot;                                                                // Vrácení kosinové podobnosti v rozsahu -1 až 1
	}

	/**
	 * Sloučí Full-Text skóre a vektorové skóre metodou Reciprocal Rank Fusion (RRF).
	 * Vrací asociativní pole [embedding_id => rrf_score] seřazené sestupně.
	 *
	 * @param array $ftScores  Mapa [embedding_id => ft_rank] (pouze > 0)
	 * @param array $vecScores Mapa [embedding_id => cosine_similarity]
	 * @param int   $k         Vyhlazovací konstanta RRF (standardně 60)
	 * @return array
	 */
	public function computeRrf( array $ftScores, array $vecScores, int $k = 60 ): array { // Hybridní sloučení obou žebříčků přes RRF
		$rrf = [];                                                                  // Výsledná mapa RRF skóre podle embedding_id

		if ( count( $ftScores ) > 0 ) {                                             // Zpracování lexikálního žebříčku z MSSQL
			arsort( $ftScores, SORT_NUMERIC );                                      // Seřazení podle Full-Text ranku sestupně
			$rank = 1;                                                              // Pořadí dokumentu v lexikálním žebříčku
			foreach ( $ftScores as $id => $score ) {                                // Přičtení RRF příspěvku za Full-Text
				if ( (float) $score <= 0.0 ) {                                      // Ignorování nulového lexikálního skóre
					continue;
				}
				$rrf[$id] = ( $rrf[$id] ?? 0.0 ) + ( 1.0 / ( $k + $rank ) );        // Přičtení váhy 1 / (k + pořadí)
				$rank++;                                                            // Posun pořadí na další záznam
			}
		}

		if ( count( $vecScores ) > 0 ) {                                            // Zpracování sémantického žebříčku z vektorů
			arsort( $vecScores, SORT_NUMERIC );                                     // Seřazení podle kosinové podobnosti sestupně
			$rank = 1;                                                              // Pořadí dokumentu ve vektorovém žebříčku
			foreach ( $vecScores as $id => $score ) {                               // Přičtení RRF příspěvku za vektorovou shodu
				if ( (float) $score <= 0.0 ) {                                      // Ignorování záporných či nulových shod
					continue;
				}
				$rrf[$id] = ( $rrf[$id] ?? 0.0 ) + ( 1.0 / ( $k + $rank ) );        // Přičtení váhy 1 / (k + pořadí)
				$rank++;                                                            // Posun pořadí na další záznam
			}
		}

		arsort( $rrf, SORT_NUMERIC );                                               // Finální seřazení výsledků od nejvyššího RRF
		return $rrf;                                                                // Vrácení seřazené mapy vítězných ID
	}
}
