<?php
declare(strict_types=1);

/**
 * RamsesMcp - mcp_tool_set_context_variable.php
 * Verze: 2.1 (18.12.2026)
 *
 * ARCHITEKTONICKÝ KONTEXT (PRO AI):
 * Tento non-generic MCP nástroj umožňuje modelu umělé inteligence explicitně
 * nastavovat nebo mazat hodnoty v dočasné paměti chatu (mcp_saved_values).
 *
 * ZMĚNY:
 * 18.12.2026 - Změna chování na atomický přepis předchozích hodnot proměnné (DELETE + INSERT
 *              v transakci) a podpora rozdělení čárkou oddělených hodnot na prvky pole
 *              v souladu s popisem parametru variable_value v MCP_tools.xlsx.
 *
 * LOGIKA PŘEPISU A POLE (ARRAY):
 * Při zadání variable_value se nejprve vymažou všechny předchozí záznamy dané proměnné
 * (např. vícenásobný výběr z nástroje select) a zapíší se nové hodnoty od indexu 0.
 * Více hodnot pro pole lze předat v jednom řetězci odděleném čárkami (např. "101, 102, 103").
 * Pokud se předá pouze variable_name (bez variable_value), celá proměnná se vymaže.
 */
class mcp_tool_set_context_variable extends McpTool {
	
	/**
	 * Hlavní výkonná metoda.
	 *
	 * @param array $params Očekávané parametry (variable_name, volitelně variable_value)
	 * @return array        Standardní formátovaná odpověď pro MCP (TSV struktura)
	 */
	public function execute(array $params): array {
		// 1. Získání identifikátoru aktuální databázové relace
		$sessionId = $GLOBALS['mcp_session_id'] ?? '';
		
		if (empty($sessionId)) {
			return $this->error("Kritická chyba: Chybí kontext databázové relace (mcp_session_id).");
		}
		
		$varName  = trim( (string) ( $params['variable_name'] ?? '' ) ); // Očištění názvu cílové proměnné
		$varValue = $params['variable_value'] ?? null;                  // Surová hodnota parametru z MCP požadavku
		
		// 2. Ochrana integrity databáze (Odpovídá CHECK constraintu tabulky mcp_saved_values)
		$isValidVarName = ( preg_match( '/^[a-z0-9_]+' . chr(36) . '/', $varName ) === 1 ); // Validace povolených znaků názvu proměnné
		if ( !$isValidVarName ) {                                       // Zamítnutí nepovolených znaků před SQL zápisem
			return $this->error("Parametr 'variable_name' obsahuje nepovolené znaky. Povolena jsou pouze malá písmena bez diakritiky, číslice a podtržítko.");
		}
		
		// 3. Parsování vstupní hodnoty (podpora prázdného vstupu, skaláru i čárkou odděleného seznamu)
		$values = [];                                                   // Cílový seznam očištěných hodnot k uložení
		if ( is_array( $varValue ) ) {                                  // Pojistka pro případ předání nativního JSON pole
			foreach ( $varValue as $rawItem ) {                         // Průchod položkami předaného pole
				$parts = explode( ',', (string) $rawItem );             // Podpora čárek i uvnitř prvku pole
				foreach ( $parts as $part ) {                           // Očištění jednotlivých hodnot
					$trimmed = trim( $part );                           // Odstranění okolních mezer
					if ( $trimmed !== '' ) {                            // Zachování '0', vyřazení prázdných řetězců
						$values[] = $trimmed;                           // Přidání platné hodnoty do seznamu
					}
				}
			}
		} elseif ( $varValue !== null ) {                               // Standardní textový vstup z MCP (skalár nebo CSV seznam)
			$rawStr = trim( (string) $varValue );                       // Očištění celého vstupního řetězce
			if ( $rawStr !== '' ) {                                     // Neprázdný vstup rozdělíme podle čárek
				$parts = explode( ',', $rawStr );                       // Rozdělení čárkou oddělených prvků pole
				foreach ( $parts as $part ) {                           // Průchod jednotlivými prvky
					$trimmed = trim( $part );                           // Odstranění mezer kolem čárek
					if ( $trimmed !== '' ) {                            // Zachování '0', ignorování prázdných segmentů
						$values[] = $trimmed;                           // Zařazení hodnoty k zápisu
					}
				}
			}
		}
		
		// -------------------------------------------------------------------------
		// REŽIM 1: Výmaz proměnné (pokud chybí hodnota nebo obsahuje jen prázdné znaky/čárky)
		// -------------------------------------------------------------------------
		if ( count( $values ) === 0 ) {                                 // Žádná hodnota k uložení -> smazání proměnné
			$sqlDelete  = "DELETE FROM mcp_saved_values WHERE wwwsession = ? AND save_as = ?";
			$stmtDelete = sqlsrv_query($this->db, $sqlDelete, [$sessionId, $varName]);
			
			if ($stmtDelete === false) {
				return $this->error("Chyba při mazání proměnné: " . print_r(sqlsrv_errors(), true));
			}
			
			$deleted = sqlsrv_rows_affected($stmtDelete);
			if ($deleted === false || $deleted < 0) {
				$deleted = 0;
			}
			sqlsrv_free_stmt($stmtDelete);
			
			return $this->success("rows\tmsg\n1\tProměnná '{$varName}' byla vymazána (smazáno záznamů: {$deleted}).");
		}
		
		// -------------------------------------------------------------------------
		// REŽIM 2: Atomický přepis proměnné (DELETE + INSERT všech prvků od indexu 0)
		// -------------------------------------------------------------------------
		if ( sqlsrv_begin_transaction( $this->db ) === false ) {        // Zahájení transakce pro atomický přepis proměnné
			return $this->error( "Chyba při zahájení databázové transakce: " . print_r( sqlsrv_errors(), true ) );
		}
		
		$sqlDelete  = "DELETE FROM mcp_saved_values WHERE wwwsession = ? AND save_as = ?"; // Smazání předchozího obsahu proměnné
		$stmtDelete = sqlsrv_query( $this->db, $sqlDelete, [ $sessionId, $varName ] ); // Provedení výmazu starých hodnot
		
		if ( $stmtDelete === false ) {                                  // Rollback při chybě mazání
			$errors = sqlsrv_errors();                                  // Zachycení chyby před rollbackem
			sqlsrv_rollback( $this->db );                               // Vrácení transakce do původního stavu
			return $this->error( "Chyba při mazání předchozích hodnot proměnné: " . print_r( $errors, true ) );
		}
		sqlsrv_free_stmt( $stmtDelete );                                // Uvolnění statementu po DELETE
		
		$sqlInsert = "INSERT INTO mcp_saved_values (wwwsession, save_as, row_index, saved_data) VALUES (?, ?, ?, ?)"; // Parametrizovaný INSERT
		
		foreach ( $values as $idx => $itemVal ) {                       // Zápis nových hodnot s indexy 0..N-1
			// Oříznutí hodnoty podle limitu sloupce v DB (NVARCHAR 200)
			if ( mb_strlen( $itemVal ) > 200 ) {                        // Kontrola maximální délky sloupce saved_data
				$itemVal = mb_substr( $itemVal, 0, 200 );               // Bezpečné zkrácení na 200 znaků
			}
			
			$stmtInsert = sqlsrv_query( $this->db, $sqlInsert, [ $sessionId, $varName, (int) $idx, $itemVal ] ); // Vložení prvku na pozici $idx
			if ( $stmtInsert === false ) {                              // Rollback při selhání vložení libovolného prvku
				$errors = sqlsrv_errors();                              // Zachycení chyby před rollbackem
				sqlsrv_rollback( $this->db );                           // Obnovení původního obsahu proměnné
				return $this->error( "Chyba při ukládání hodnoty do DB: " . print_r( $errors, true ) );
			}
			sqlsrv_free_stmt( $stmtInsert );                            // Uvolnění statementu po INSERT
		}
		
		if ( sqlsrv_commit( $this->db ) === false ) {                   // Potvrzení transakce s novými hodnotami
			$errors = sqlsrv_errors();                                  // Zachycení chyby commitu
			sqlsrv_rollback( $this->db );                               // Bezpečnostní rollback
			return $this->error( "Chyba při potvrzení transakce: " . print_r( $errors, true ) );
		}
		
		$savedCount = count( $values );                                 // Počet nově uložených hodnot
		if ( $savedCount === 1 ) {                                      // Zpráva pro skalární přepis
			return $this->success( "rows\tmsg\n1\tHodnota byla úspěšně nastavena do proměnné '{$varName}' (předchozí hodnoty přepsány)." );
		}
		
		return $this->success( "rows\tmsg\n{$savedCount}\tDo proměnné '{$varName}' bylo úspěšně uloženo {$savedCount} hodnot (předchozí hodnoty přepsány)." );
	}
}
