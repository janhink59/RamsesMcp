<?php
declare(strict_types=1);

require_once dirname( __DIR__ ) . '/McpRagClient.php';

/**
 * RamsesMcp - mcp_tool_search_rag.php
 * Verze: 1.0 (21.12.2026)
 *
 * ARCHITEKTONICKÝ KONTEXT (PRO AI):
 * Negenerický MCP nástroj (is_generic = 0 v tabulce mcp_tool, název 'search_rag')
 * pro on-premise hybridní vyhledávání metodou RRF (MSSQL Full-Text + kosinová podobnost v PHP).
 *
 * PRŮBĚH VYKONÁNÍ:
 * 1. Získá vektor dotazu z lokální služby Ollama (McpRagClient).
 * 2. Zavolá proceduru p_mcp_rag_search_candidates pod aktuálním @@SPID (vrací jen oprávněné řádky).
 * 3. Spočítá skalární součin pouze u oprávněných kandidátů a sloučí pořadí přes RRF (k = 60).
 * 4. Dotáhne heading a content přes OPENJSON (MSSQL 2019 / CL 150) jen pro vítězných Top K řádků.
 * 5. Vrátí úspornou TSV tabulku s entity_key jako prvním sloupcem (kompatibilní se save_as).
 *
 * OČEKÁVANÉ PARAMETRY V mcp_tool_param:
 * - query       (string, povinný)   : Vyhledávací dotaz v přirozeném jazyce
 * - entity_type (string, volitelný) : Filtr typu entity (např. asset, regulation, threat)
 * - top_k       (int, volitelný)    : Počet vrácených výsledků (výchozí 5, max 25)
 */
class mcp_tool_search_rag extends McpTool {

	/**
	 * Hlavní výkonná metoda MCP nástroje pro hybridní RRF vyhledávání.
	 *
	 * @param array $params Validované vstupní parametry z orchestrátoru
	 * @return array
	 */
	public function execute( array $params ): array {                               // Vstupní bod hybridního RAG vyhledávání
		global $config;                                                             // Globální konfigurace s nastavením Ollamy

		$query = trim( (string) ( $params['query'] ?? '' ) );                       // Očištění vyhledávacího dotazu uživatele
		if ( $query === '' ) {                                                      // Kontrola neprázdnosti dotazu
			return $this->error( 'Parametr query nesmí být prázdný.' );             // Chybová odpověď pro prázdný dotaz
		}

		$entityType = trim( (string) ( $params['entity_type'] ?? '' ) );            // Volitelné omezení na typ entity
		if ( $entityType !== '' ) {                                                 // Validace povolených znaků typu entity
			$isValidType = ( preg_match( '/^[a-z0-9_]+' . chr(36) . '/', $entityType ) === 1 ); // Bezpečný regex bez literálu dolaru
			if ( ! $isValidType ) {                                                 // Odmítnutí nepovolených znaků
				return $this->error( 'Parametr entity_type smí obsahovat pouze malá písmena, číslice a podtržítko.' ); // Návrat chyby
			}
		} else {
			$entityType = null;                                                     // NULL znamená vyhledávání napříč všemi entitami
		}

		$topK = isset( $params['top_k'] ) ? (int) $params['top_k'] : 5;             // Výchozí počet vrácených úryvků
		if ( $topK < 1 ) {                                                          // Dolní mez pro počet výsledků
			$topK = 5;                                                              // Bezpečný výchozí počet
		}
		if ( $topK > 25 ) {                                                         // Ochrana kontextového okna LLM před zahlcením
			$topK = 25;                                                             // Horní strop vrácených výsledků
		}

		$ollamaUrl = (string) ( $config['mcp']['ollama_url'] ?? ( 'http://' . 'localhost:11434' ) ); // URL lokální Ollamy
		$modelName = (string) ( $config['mcp']['rag_model'] ?? 'bge-m3' );          // Název aktivního embedding modelu

		try {
			// 1. Vektorizace vyhledávacího dotazu (s případným query prefixem pro mxbai)
			$ragClient = new McpRagClient( $ollamaUrl, $modelName, 30 );            // Inicializace RAG klienta pro dotaz
			$queryVector = $ragClient->embedText( $query, true );                   // Výpočet L2-normalizovaného vektoru dotazu

			// 2. Získání oprávněných kandidátů a jejich Full-Text ranků z MSSQL (pod @@SPID)
			$sqlCandidates = "EXEC dbo.p_mcp_rag_search_candidates @model_name = ?, @entity_type = ?, @query_text = ?"; // Bezpečnostní SP
			$candParams = [                                                         // Vázané parametry pro výběr kandidátů
				[ $modelName, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STRING( 'UTF-8' ) ],  // Název embedding modelu
				$entityType,                                                        // Volitelný typ entity nebo NULL
				[ $query, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STRING( 'UTF-8' ) ]       // Dotaz pro FREETEXTTABLE v UTF-8
			];

			$stmtCand = sqlsrv_query( $this->db, $sqlCandidates, $candParams );     // Spuštění bezpečnostní procedury pod @@SPID
			if ( $stmtCand === false ) {                                            // Ošetření chyby SQL procedury
				return $this->error( 'Chyba při načítání RAG kandidátů: ' . print_r( sqlsrv_errors(), true ) ); // Návrat chyby
			}

			$ftScores = [];                                                         // Mapa [embedding_id => ft_rank]
			$vecScores = [];                                                        // Mapa [embedding_id => cosine_similarity]
			$metaMap = [];                                                          // Lehká metadata kandidátů bez textu

			// 3. Výpočet kosinové podobnosti POUZE nad řádky schválenými SQL bránou
			while ( $row = sqlsrv_fetch_array( $stmtCand, SQLSRV_FETCH_ASSOC ) ) {  // Postupné čtení oprávněných kandidátů
				$embId = (int) $row['embedding_id'];                                // Primární klíč chunku v mcp_embedding
				$ftRank = (int) ( $row['ft_rank'] ?? 0 );                           // Lexikální rank z FREETEXTTABLE
				$binVec = (string) ( $row['embedding'] ?? '' );                     // Binární vektor z VARBINARY(MAX)

				$docVector = $ragClient->unpackVector( $binVec );                   // Rozbalení 32bit float vektoru
				$cosSim = $ragClient->dotProduct( $queryVector, $docVector );       // Kosinová podobnost přes skalární součin

				if ( $ftRank > 0 ) {                                                // Registrace nenulového Full-Text skóre
					$ftScores[$embId] = $ftRank;                                    // Zápis do lexikálního žebříčku
				}
				if ( $cosSim > 0.0 ) {                                              // Registrace kladné sémantické shody
					$vecScores[$embId] = $cosSim;                                   // Zápis do vektorového žebříčku
				}

				$metaMap[$embId] = [                                                // Uchování základních metadat pro výstup
					'entity_key'  => (string) $row['entity_key'],                   // Klíč zdrojové entity (pro save_as)
					'entity_type' => (string) $row['entity_type'],                  // Typ entity (asset, regulation, threat...)
					'chunk_index' => (int) $row['chunk_index'],                     // Pořadové číslo chunku v dokumentu
					'ft_rank'     => $ftRank,                                       // Původní Full-Text rank pro diagnostiku
					'vec_score'   => $cosSim                                        // Kosinová podobnost pro diagnostiku
				];
			}
			sqlsrv_free_stmt( $stmtCand );                                          // Uvolnění statementu kandidátů

			if ( count( $metaMap ) === 0 ) {                                        // Žádné oprávněné indexované záznamy
				return $this->success( "Žádná data pro vyhledávání v RAG nebyla nalezena." ); // Informace pro LLM
			}

			// 4. Hybridní sloučení obou žebříčků pomocí RRF (k = 60)
			$rrfRanked = $ragClient->computeRrf( $ftScores, $vecScores, 60 );       // Sloučení Full-Textu a vektorů přes RRF
			$topIds = array_slice( array_keys( $rrfRanked ), 0, $topK );            // Výběr vítězných Top K identifikátorů

			if ( count( $topIds ) === 0 ) {                                         // Žádný záznam nedosáhl kladné shody
				return $this->success( "Pro zadaný dotaz nebyla nalezena žádná relevantní shoda." ); // Informace pro LLM
			}

			// 5. Stažení textového obsahu POUZE pro vítězné Top K záznamy (využívá OPENJSON v MSSQL 2019 / CL 150)
			$idsJson = json_encode( $topIds );                                      // Serializace pole celých čísel do JSONu
			$sqlDetails = "
				SELECT
					e.embedding_id,
					e.heading,
					e.content
				FROM dbo.mcp_embedding AS e
				INNER JOIN OPENJSON(?) AS j
					ON TRY_CONVERT(INT, j.[value]) = e.embedding_id
			";
			$stmtDet = sqlsrv_query( $this->db, $sqlDetails, [ $idsJson ] );        // Načtení textů výhradně pro Top K vítězů
			if ( $stmtDet === false ) {                                             // Ošetření chyby při načítání detailů
				return $this->error( 'Chyba při načítání textů vítězných výsledků: ' . print_r( sqlsrv_errors(), true ) ); // Návrat chyby
			}

			$textMap = [];                                                          // Mapa textových obsahů podle embedding_id
			while ( $detRow = sqlsrv_fetch_array( $stmtDet, SQLSRV_FETCH_ASSOC ) ) { // Průchod vítěznými záznamy
				$detId = (int) $detRow['embedding_id'];                             // Primární klíč vítězného chunku
				$textMap[$detId] = [                                                // Uložení nadpisu a obsahu do mapy
					'heading' => (string) ( $detRow['heading'] ?? '' ),             // Nadpis entity nebo sekce dokumentu
					'content' => (string) ( $detRow['content'] ?? '' )              // Plný text chunku nebo souhrn entity
				];
			}
			sqlsrv_free_stmt( $stmtDet );                                           // Uvolnění statementu detailů

			// 6. Sestavení úsporného TSV výstupu (entity_key jako první sloupec pro kompatibilitu se save_as)
			$lines = [];                                                            // Řádky výsledné TSV tabulky
			$lines[] = "entity_key\tentity_type\tchunk_index\theading\trrf_score\tft_rank\tvec_score\tsnippet"; // Hlavička sloupců

			foreach ( $topIds as $winId ) {                                         // Sestavení řádků přesně v RRF pořadí
				if ( ! isset( $metaMap[$winId] ) ) {                                // Pojistka existence metadat
					continue;
				}
				$m = $metaMap[$winId];                                              // Metadata vítězného záznamu
				$t = $textMap[$winId] ?? [ 'heading' => '', 'content' => '' ];      // Textový detail vítězného záznamu

				$cleanHeading = str_replace( [ "\r", "\n", "\t" ], ' ', $t['heading'] ); // Očištění nadpisu pro TSV
				$cleanContent = str_replace( [ "\r", "\n", "\t" ], ' ', $t['content'] ); // Očištění textu pro TSV
				if ( mb_strlen( $cleanContent ) > 600 ) {                           // Zkrácení příliš dlouhého úryvku pro úsporu tokenů
					$cleanContent = mb_substr( $cleanContent, 0, 600 ) . '...';     // Přidání trojtečky na konec zkráceného textu
				}

				$cols = [                                                           // Pole buněk jednoho TSV řádku
					$m['entity_key'],                                               // Klíč entity (ukládá se do mcp_saved_values)
					$m['entity_type'],                                              // Typ entity
					(string) $m['chunk_index'],                                     // Index chunku pro případné dočtení okolí
					$cleanHeading,                                                  // Nadpis záznamu
					number_format( (float) $rrfRanked[$winId], 5, '.', '' ),        // Výsledné RRF skóre
					(string) $m['ft_rank'],                                         // Full-Text skóre z MSSQL
					number_format( (float) $m['vec_score'], 4, '.', '' ),           // Kosinová podobnost vektorů
					$cleanContent                                                   // Textový úryvek pro LLM
				];
				$lines[] = implode( "\t", $cols );                                  // Spojení buněk tabulátorem
			}

			return $this->success( implode( "\n", $lines ) );                       // Návrat formátovaného TSV výsledku do orchestrátoru

		} catch ( Throwable $e ) {                                                  // Zachycení chyb Ollamy či databáze
			return $this->error( $e->getMessage() );                                // Bezpečné předání chyby do MCP odpovědi
		}
	}
}
