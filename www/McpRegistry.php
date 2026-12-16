<?php
declare(strict_types=1);

/**
 * Registr MCP nástrojů.
 * Verze: 2.1 (16.12.2026)
 *
 * Odpovídá za dotázání databáze, extrakci metadat a jejich formátování
 * do podoby JSON Schema, kterému MCP klienti (např. Ollama) nativně rozumí.
 *
 * ZMĚNY:
 * 16.12.2026 - Mapování typu bigint na JSON string + pattern (ochrana proti zaokrouhlení
 *              64bitových ID v JS/IEEE-754 klientech), mapování int/bit na integer,
 *              řazení parametrů dle sort_order a doplnění sqlsrv_free_stmt().
 *
 * NÁVAZNOSTI:
 * - Voláno z db_interface::getToolsForMain().
 * - Tabulky: mcp_tool, mcp_tool_param.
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

		// Převod asociativního pole na indexované pole, které vyžaduje MCP specifikace (seznam).
		return array_values($tools);
	}
}