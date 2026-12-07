<?php
declare(strict_types=1);

/*
################################################################################
	PasswordAuth.php — Kryptografické hashování a ověřování hesel pro Ramses
	Verze: 1.0 (07.12.2026)

	1. Role souboru:
	   Zajišťuje bezpečné hashování hesel algoritmem PBKDF2-HMAC-SHA256 se solí,
	   ověřování hesel včetně zpětné kompatibility se starým MD5 a detekci
	   nutnosti přepočtu hashe (rehash).

	2. Binární formát ukládaný v HEX (106 znaků [0-9a-f] do varchar(255)):
	   - 1 B : verze formátu (0x01 = PBKDF2-HMAC-SHA256)
	   - 4 B : počet iterací jako unsigned 32-bit big-endian (600000)
	   - 16 B: náhodná kryptografická sůl (random_bytes)
	   - 32 B: odvozený hash z hash_pbkdf2('sha256', ..., 32, true)
	   Celkem 53 bajtů -> bin2hex() = 106 znaků.

	3. Návaznosti:
	   - Připojeno z RamsesLib.php přes require_once("PasswordAuth.php").
	   - Voláno z login.php, page_pwdchange.php a form_useredit.php.
	   - Data ukládána do sloupců ramses_user.pwd a ramses_user.temporary_pwd.

	4. Očekávaný kontext:
	   Bezstavový knihovní modul bez závislosti na globálních proměnných,
	   $_SESSION nebo databázovém spojení.
################################################################################
*/

const RAMSES_PWD_VERSION = 1;
const RAMSES_PWD_ALGO = 'sha256';
const RAMSES_PWD_ITERATIONS = 600000;
const RAMSES_PWD_MIN_ITERATIONS = 10000;
const RAMSES_PWD_MAX_ITERATIONS = 10000000;
const RAMSES_PWD_SALT_LEN = 16;
const RAMSES_PWD_HASH_LEN = 32;
const RAMSES_PWD_BINARY_LEN = 53;
const RAMSES_PWD_HEX_LEN = 106;
const RAMSES_PWD_MD5_HEX_LEN = 32;

/**
 * Vytvoří solený PBKDF2-HMAC-SHA256 hash hesla zakódovaný do HEX řetězce (106 znaků).
 */
function ramses_hash_password( string $plainPassword ): string {             // Vstupní heslo v otevřeném textu
	$salt = random_bytes( RAMSES_PWD_SALT_LEN );                            // Generování kryptograficky bezpečné 16B soli
	$derived = hash_pbkdf2(                                                 // Výpočet odvozeného klíče PBKDF2-HMAC-SHA256
		RAMSES_PWD_ALGO,
		$plainPassword,                                                     // Heslo v otevřeném textu pro derivaci klíče
		$salt,                                                              // Náhodná 16B sůl unikátní pro tento záznam
		RAMSES_PWD_ITERATIONS,
		RAMSES_PWD_HASH_LEN,
		true
	);
	$header = pack( 'CN', RAMSES_PWD_VERSION, RAMSES_PWD_ITERATIONS );      // Hlavička 1B verze + 4B počet iterací (big-endian)
	$binary = $header . $salt . $derived;                                   // Složení výsledné 53B binární struktury
	return bin2hex( $binary );                                              // Převod binární struktury na 106znakový HEX řetězec
}

/**
 * Rozpozná, zda uložený řetězec představuje starý 32znakový MD5 hash.
 */
function ramses_is_legacy_md5_hash( string $storedHash ): bool {            // Uložená hodnota ze sloupce pwd nebo temporary_pwd
	$isLen = ( strlen( $storedHash ) === RAMSES_PWD_MD5_HEX_LEN );          // Kontrola přesné délky 32 znaků pro MD5
	$isHex = ctype_xdigit( $storedHash );                                   // Kontrola výskytu pouze hexadecimálních znaků
	return ( $isLen AND $isHex );                                           // Vrátí true pouze pro platný 32znakový MD5 hash
}

/**
 * Ověří zadané heslo proti uloženému hashi (podporuje nový PBKDF2 HEX i starý MD5).
 */
function ramses_verify_password( string $plainPassword, string $storedHash ): bool { // Heslo z formuláře a uložený hash z DB
	if ( $plainPassword === '' ) {                                          // Prázdné heslo nikdy neprojde ověřením
		return false;
	}
	if ( $storedHash === '' ) {                                             // Prázdný hash v databázi nelze ověřit
		return false;
	}
	if ( ramses_is_legacy_md5_hash( $storedHash ) ) {                       // Zpětná kompatibilita se starým 32znakovým MD5
		$expectedMd5 = strtolower( $storedHash );                           // Normalizace uloženého MD5 na malá písmena
		$computedMd5 = md5( $plainPassword );                               // Výpočet MD5 zadaného hesla pro jednorázové ověření
		return hash_equals( $expectedMd5, $computedMd5 );                   // Časově konstantní porovnání MD5 hashů
	}
	if ( strlen( $storedHash ) !== RAMSES_PWD_HEX_LEN ) {                   // Neznámá nebo poškozená délka nového hashe
		return false;
	}
	if ( ctype_xdigit( $storedHash ) === false ) {                          // Řetězec musí obsahovat výhradně znaky HEX
		return false;
	}
	$binary = hex2bin( $storedHash );                                       // Převod 106znakového HEX zpět na 53B binární data
	if ( $binary === false ) {                                              // Ošetření selhání dekódování HEX
		return false;
	}
	if ( strlen( $binary ) !== RAMSES_PWD_BINARY_LEN ) {                    // Ověření přesné délky binární struktury
		return false;
	}
	$header = unpack( 'Cversion/Niterations', substr( $binary, 0, 5 ) );    // Rozbalení 1B verze a 4B počtu iterací
	if ( $header === false ) {                                              // Ošetření chyby při rozbalení hlavičky
		return false;
	}
	$version = (int)$header['version'];                                     // Extrahované číslo verze formátu hashe
	$iterations = (int)$header['iterations'];                               // Extrahovaný počet iterací PBKDF2
	if ( $version !== RAMSES_PWD_VERSION ) {                                // Nepodporovaná verze formátu hashe
		return false;
	}
	if ( $iterations < RAMSES_PWD_MIN_ITERATIONS ) {                        // Ochrana proti podvrženému nízkému počtu iterací
		return false;
	}
	if ( $iterations > RAMSES_PWD_MAX_ITERATIONS ) {                        // Ochrana CPU proti přetížení extrémním počtem iterací
		return false;
	}
	$salt = substr( $binary, 5, RAMSES_PWD_SALT_LEN );                      // Extrakce 16B soli z binární struktury
	$expectedHash = substr( $binary, 21, RAMSES_PWD_HASH_LEN );             // Extrakce 32B uloženého odvozeného klíče
	$computedHash = hash_pbkdf2(                                            // Přepočet klíče ze zadaného hesla a uložené soli
		RAMSES_PWD_ALGO,
		$plainPassword,                                                     // Zadané heslo v otevřeném textu
		$salt,                                                              // Původní 16B sůl načtená z databáze
		$iterations,                                                        // Počet iterací uložený v hlavičce hashe
		RAMSES_PWD_HASH_LEN,
		true
	);
	return hash_equals( $expectedHash, $computedHash );                     // Časově konstantní porovnání binárních hashů
}

/**
 * Určí, zda má být uložený hash při úspěšném přihlášení přepočítán novou metodou.
 */
function ramses_password_needs_rehash( string $storedHash ): bool {         // Uložený hash ze sloupce ramses_user.pwd
	if ( $storedHash === '' ) {                                             // Prázdný sloupec se nepřepočítává
		return false;
	}
	if ( ramses_is_legacy_md5_hash( $storedHash ) ) {                       // Staré MD5 vyžaduje okamžitou migraci na PBKDF2
		return true;
	}
	if ( strlen( $storedHash ) !== RAMSES_PWD_HEX_LEN ) {                   // Neočekávaný formát označíme k přepočtu
		return true;
	}
	if ( ctype_xdigit( $storedHash ) === false ) {                          // Neplatný HEX formát označíme k přepočtu
		return true;
	}
	$binary = hex2bin( $storedHash );                                       // Dekódování HEX na binární hlavičku
	if ( $binary === false ) {                                              // Nečitelné binární data vyžadují přepočet
		return true;
	}
	$header = unpack( 'Cversion/Niterations', substr( $binary, 0, 5 ) );    // Načtení verze a počtu iterací z hlavičky
	if ( $header === false ) {                                              // Poškozená hlavička vyžaduje přepočet
		return true;
	}
	$version = (int)$header['version'];                                     // Uložená verze kryptografického formátu
	$iterations = (int)$header['iterations'];                               // Uložený počet iterací PBKDF2
	$oldVersion = ( $version !== RAMSES_PWD_VERSION );                      // Příznak zastaralé verze formátu
	$weakIterations = ( $iterations < RAMSES_PWD_ITERATIONS );              // Příznak nižšího počtu iterací než aktuální standard
	return ( $oldVersion OR $weakIterations );                              // Rehash je nutný při starší verzi nebo slabších iteracích
}

/**
 * Vyrovná dobu odezvy při přihlášení neexistujícího účtu (ochrana proti časové enumeraci).
 */
function ramses_dummy_verify( string $plainPassword ): void {               // Heslo zadané pro neexistující uživatelské jméno
	$dummySalt = str_repeat( "\x00", RAMSES_PWD_SALT_LEN );                 // Fixní 16B zástupná sůl pro časové vyrovnání
	hash_pbkdf2(                                                            // Spuštění výpočtu PBKDF2 se stejným počtem iterací
		RAMSES_PWD_ALGO,
		$plainPassword,                                                     // Zadané heslo pro srovnatelnou zátěž CPU
		$dummySalt,                                                         // Zástupná sůl (výsledek se zahazuje)
		RAMSES_PWD_ITERATIONS,
		RAMSES_PWD_HASH_LEN,
		true
	);
}