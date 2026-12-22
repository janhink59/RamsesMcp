<?php
declare(strict_types=1);

/**
 * Registr MCP nástrojů.
 * Verze: 2.2 (22.12.2026)
 *
 * Odpovídá za dotázání databáze, extrakci metadat a jejich formátování
 * do podoby JSON Schema, kterému MCP klienti (např. Ollama) nativně rozumí.
 *
 * ZMĚNY:
 * 22.12.2026 - Dynamické obohacení parametru search_rag.entity_type (enum + popisky)
 *              průnikem slovníku z www/rag_entity_types.php (include) a reálně
 *              zaindexovaných typů entit v dbo.mcp_embedding pro aktivní rag_model.
 * 16.12.2026 - Mapování typu bigint na JSON string + pattern (ochrana proti zaokrouhlení
 *              64bitových ID v JS/IEEE-754 klientech), mapování int/bit na integer,
 *              řazení parametrů dle sort_order a doplnění sqlsrv_free_stmt().
 *
 * NÁVAZNOSTI:
 * - Voláno z db_interface::getToolsForMain().
 * - Tabulky: mcp_tool, mcp_tool_param, dbo.mcp_embedding (volitelně pro search_rag).
 * - Slovník RAG entit: www/rag_entity_types.php (připojovaný přes include).
 */
class McpRegistry {
	/** @var resource $db Drží aktivní spojení na MSSQL přes sqlsrv_connect. */
	private $db;

	/**
	 * Konstruktor přijímá databázové spojení.
	 *
	 * @param resource $db
	 */
	public function __construct($db) {
		$this->db = $db;
	}

	/**
	 * Načte všechny povolené nástroje a zanořené definice jejich parametrů z DB.
	 *
	 * @return array Strukturované pole připravené k serializaci do JSONu pro tools/list.
	 */
	public function getTools(): array {
		// Sloupec is_generic je nezbytný pro UI Dashboard a správné směrování v index.php.
		// Samotný MCP protokol tento údaj ignoruje, ale my ho neseme s sebou pro lokální logiku.
		$sql = "SELECT t.name, t.title AS tool_title, t.description, t.is_generic, 
					   p.param_name, p.param_title, p.param_type, p.description AS param_desc, p.is_required,
					   p.sort_order
				FROM mcp_tool t
				LEFT JOIN mcp_tool_param p ON t.mcp_tool = p.mcp_tool
				ORDER BY t.name ASC, p.sort_order ASC, p.param_name ASC";     // Seřazení nástrojů a parametrů dle sort_order

		$query = sqlsrv_query($this->db, $sql);
		
		// Při selhání dotazu se tiše vrátí prázdné pole, router to nevnímá jako kritickou chybu.
		if ($query === false) {
			return [];
		}

		$tools = [];
		while ($row = sqlsrv_fetch_array($query, SQLSRV_FETCH_ASSOC)) {
			$tName = $row['name'];
			
			// Pokud nástroj ještě není v poli definován, vytvoříme pro něj kořenový uzel.
			if (!isset($tools[$tName])) {
				// BEZPEČNÉ PŘETYPOVÁNÍ: Ošetření proti anomáliím nativního sqlsrv ovladače.
				$isGeneric = isset($row['is_generic']) && (int)$row['is_generic'] === 1;
				
				$tools[$tName] = [
					"name"        => $tName,
					"title"       => $row['tool_title'],
					"description" => ($row['tool_title'] !== '' ? $row['tool_title'] . " - " : "") . $row['description'],
					"is_generic"  => $isGeneric,
					"inputSchema" => [
						"type"       => "object",
						"properties" => [],
						"required"   => []
					]
				];
			}

			// Pokud má nástroj navázané parametry, vložíme je do struktury inputSchema -> properties.
			if ($row['param_name']) {
				// Normalizace databázových typů na standardní datové typy podporované JSON Schema.
				// Typ bigint předáváme jako string, aby jej JS/JSON klienty nezaokrouhlily přes IEEE-754 double.
				$paramType = strtolower( trim( (string) $row['param_type'] ) ); // Normalizace názvu typu z metadat DB
				$paramDesc = (string) ( $row['param_desc'] ?? '' );             // Základní popis parametru pro AI klienta

				if ( $paramType === 'bigint' ) {                                // 64bitové celé číslo bezpečně přenášené jako řetězec
					$jsonType = 'string';                                       // Ochrana proti ztrátě přesnosti nad 2^53 - 1
					$paramDesc .= ' (64bitové celé číslo předané jako text)';   // Upřesnění formátu pro LLM model
				} elseif ( $paramType === 'int' OR $paramType === 'smallint' OR $paramType === 'tinyint' OR $paramType === 'bit' ) { // Celá čísla v 32bitovém rozsahu
					$jsonType = 'integer';                                      // Standardní celočíselný typ JSON Schema
				} elseif ( $paramType === 'number' ) {                          // Obecná číselná hodnota
					$jsonType = 'number';                                       // Standardní číselný typ JSON Schema
				} else {
					$jsonType = 'string';                                       // Výchozí textový typ (string, uuid, date, datetime)
					if ( $paramType === 'uuid' ) {                              // Doplnění nápovědy formátu pro UUID
						$paramDesc .= ' (UUID)';                                // Označení očekávaného formátu UUID v popisu
					}
				}

				$schemaProp = [                                                 // Sestavení definice parametru pro JSON Schema
					"type"        => $jsonType,                                 // Cílový JSON Schema datový typ
					"title"       => $row['param_title'],                       // Lidsky čitelný popisek parametru
					"description" => $paramDesc                                 // Popis parametru včetně případné typové poznámky
				];

				if ( $paramType === 'bigint' ) {                                // Doplnění regulárního výrazu pro číselný řetězec
					$schemaProp["pattern"] = "^-?[0-9]+" . chr(36);             // Povolení výhradně celého čísla v textové podobě
				}

				$tools[$tName]['inputSchema']['properties'][$row['param_name']] = $schemaProp; // Zápis definice parametru do schématu

				// Záznam povinného pole do pole required, jak definuje MCP specifikace.
				if ($row['is_required']) {
					$tools[$tName]['inputSchema']['required'][] = $row['param_name'];
				}
			}
		}

		sqlsrv_free_stmt( $query );                                             // Uvolnění výsledku dotazu před návratem

		// Dynamické doplnění platných RAG typů entit (enum + popisy) pro nástroj search_rag
		if ( isset( $tools['search_rag']['inputSchema']['properties']['entity_type'] ) ) { // Ověření přítomnosti parametru entity_type
			$tools['search_rag']['inputSchema']['properties']['entity_type'] = $this->enrichSearchRagEntityType( $tools['search_rag']['inputSchema']['properties']['entity_type'] ); // Obohacení JSON Schema pro AI
		}

		// Převod asociativního pole na indexované pole, které vyžaduje MCP specifikace (seznam).
		return array_values($tools);
	}

	/**
	 * Obohatí JSON Schema parametru search_rag.entity_type o enum a kompaktní popisky
	 * z průniku slovníku www/rag_entity_types.php a reálně zaindexovaných typů v DB.
	 *
	 * @param array $schemaProp Základní definice parametru entity_type z mcp_tool_param
	 * @return array
	 */
	private function enrichSearchRagEntityType( array $schemaProp ): array {    // Obohacení schématu parametru entity_type
		$definedTypes = $this->loadRagEntityTypes();                            // Načtení slovníku entit přes include
		if ( count( $definedTypes ) === 0 ) {                                   // Prázdný slovník -> ponecháme základní schéma
			return $schemaProp;                                                 // Návrat původní definice parametru
		}

		$indexedTypes = $this->fetchIndexedRagEntityTypes();                    // Načtení reálně zaindexovaných typů z DB
		if ( count( $indexedTypes ) === 0 ) {                                   // Žádná zaindexovaná data -> nevkládáme prázdný enum
			return $schemaProp;                                                 // Návrat původní definice parametru
		}

		$activeEnum = [];                                                       // Platné klíče z průniku slovníku a DB
		$descParts = [];                                                        // Textový výčet platných entit s popisky
		foreach ( $indexedTypes as $dbEntityType ) {                            // Průchod zaindexovanými typy entit v DB
			if ( ! array_key_exists( $dbEntityType, $definedTypes ) ) {         // Průnik se slovníkem rag_entity_types.php
				continue;
			}
			$activeEnum[] = $dbEntityType;                                      // Přidání platného klíče do enumu
			$label = $definedTypes[$dbEntityType];                              // Načtení popisu entity ze slovníku
			if ( $label !== '' ) {                                              // Formátování položky s popisem
				$descParts[] = $dbEntityType . ' (' . $label . ')';             // Složení klíče a českého popisku
			} else {                                                            // Formátování položky bez vyplněného popisu
				$descParts[] = $dbEntityType;                                   // Samotný klíč entity
			}
		}

		if ( count( $activeEnum ) === 0 ) {                                     // Průnik je prázdný -> nevkládáme prázdný enum
			return $schemaProp;                                                 // Návrat původní definice parametru
		}

		$schemaProp['enum'] = $activeEnum;                                      // Omezení vstupu AI pouze na platné klíče entit
		$baseDesc = rtrim( (string) ( $schemaProp['description'] ?? '' ) );     // Původní popis parametru z databáze
		$suffix = 'Dostupné typy entit: ' . implode( ', ', $descParts ) . '.';  // Kompaktní přehled dostupných entit pro LLM
		$schemaProp['description'] = ( $baseDesc !== '' ) ? ( $baseDesc . ' ' . $suffix ) : $suffix; // Spojení popisu a seznamu entit

		return $schemaProp;                                                     // Návrat obohacené definice parametru
	}

	/**
	 * Načte mapu [entity_type => popis] ze souboru www/rag_entity_types.php příkazem include.
	 *
	 * @return array
	 */
	private function loadRagEntityTypes(): array {                              // Načtení konfigurovaného slovníku RAG entit
		$filePath = __DIR__ . '/rag_entity_types.php';                          // Cesta k souboru se slovníkem entit
		if ( ! file_exists( $filePath ) ) {                                     // Bezpečný návrat při absenci souboru
			return [];
		}

		$rag_entity_types = [];                                                 // Lokální inicializace cílového pole před include
 		include $filePath;                                                      // Vložení souboru (vždy include, nikoli include_once)

		$rawMap = [];                                                           // Pracovní proměnná pro normalizaci položek
		if ( is_array( $rag_entity_types ) AND count( $rag_entity_types ) > 0 ) { // Prioritní čtení pole $rag_entity_types
			$rawMap = $rag_entity_types;                                        // Převzetí načteného slovníku
		}
		
		$normalized = [];                                                       // Očištěná mapa [lowercase_key => trim_desc]
		foreach ( $rawMap as $rawKey => $rawDesc ) {                            // Normalizace klíčů a textových popisů
			$cleanKey = strtolower( trim( (string) $rawKey ) );                 // Očištění klíče entity
			if ( $cleanKey === '' ) {                                           // Přeskočení prázdného klíče
				continue;
			}
			$isValidKey = ( preg_match( '/^[a-z0-9_]+' . chr(36) . '/', $cleanKey ) === 1 ); // Validace povolených znaků klíče
			if ( ! $isValidKey ) {                                              // Ignorování neplatného názvu entity
				continue;
			}
			$normalized[$cleanKey] = trim( (string) $rawDesc );                 // Zápis normalizovaného popisu entity
		}

		return $normalized;                                                     // Návrat očištěného slovníku entit
	}

	/**
	 * Vrátí seznam typů entit, které mají v dbo.mcp_embedding spočítané vektory pro aktivní rag_model.
	 *
	 * @return array
	 */
	private function fetchIndexedRagEntityTypes(): array {                      // Načtení reálně zaindexovaných entit z DB
		global $config;                                                         // Globální konfigurace s aktivním rag_model

		$modelName = trim( (string) ( $config['mcp']['rag_model'] ?? 'bge-m3' ) ); // Název aktivního embedding modelu
		if ( $modelName === '' ) {                                              // Fallback pro prázdnou konfiguraci modelu
			$modelName = 'bge-m3';                                              // Výchozí model shodný s rag_indexer.php
		}

		$sqlCheck = "SELECT OBJECT_ID(N'dbo.mcp_embedding', N'U') AS obj_id";   // Ověření existence tabulky mcp_embedding
		$stmtCheck = sqlsrv_query( $this->db, $sqlCheck );                      // Spuštění kontroly existence tabulky
		if ( $stmtCheck === false ) {                                           // Tichý návrat při chybě kontroly
			return [];
		}
		$checkRow = sqlsrv_fetch_array( $stmtCheck, SQLSRV_FETCH_ASSOC );       // Načtení výsledku OBJECT_ID
		sqlsrv_free_stmt( $stmtCheck );                                         // Uvolnění statementu kontroly
		if ( ! is_array( $checkRow ) OR empty( $checkRow['obj_id'] ) ) {        // Tabulka mcp_embedding v této DB ještě neexistuje
			return [];
		}

		$sqlTypes = implode( "\n", [                                            // Výběr existujících zaindexovaných typů entit
			"SELECT DISTINCT",
			"	e.entity_type",
			"FROM dbo.mcp_embedding AS e",
			"WHERE e.model_name = ?",
			"	AND e.embedding IS NOT NULL",
			"	AND e.dimensions > 0",
			"ORDER BY e.entity_type ASC"
		] );
		$stmtTypes = sqlsrv_query( $this->db, $sqlTypes, [ $modelName ] );      // Spuštění dotazu pro aktivní rag_model
		if ( $stmtTypes === false ) {                                           // Tichý návrat při selhání dotazu
			return [];
		}

		$indexed = [];                                                          // Výsledný seznam zaindexovaných typů entit
		while ( $row = sqlsrv_fetch_array( $stmtTypes, SQLSRV_FETCH_ASSOC ) ) { // Průchod vrácenými typy entit
			$eType = strtolower( trim( (string) ( $row['entity_type'] ?? '' ) ) ); // Normalizace názvu entity z DB
			if ( $eType !== '' ) {                                              // Přidání neprázdného typu entity
				$indexed[] = $eType;                                            // Zápis typu do seznamu
			}
		}
		sqlsrv_free_stmt( $stmtTypes );                                         // Uvolnění statementu dotazu na entity

		return $indexed;                                                        // Návrat seznamu zaindexovaných typů entit
	}
}
