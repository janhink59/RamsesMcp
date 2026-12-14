<?php
/**
 * =============================================================================
 * Verze: 2026-12-02 17:50
 * Soubor: ../BuildRelease.php
 * Účel: Společný nástroj pro sestavení databázových (.sql) i aplikačních (.php)
 *       balíčků podle manifestu předaného jako 1. parametr příkazové řádky.
 *       Umístěn v nadřízeném adresáři společném pro SQL i PHP složku.
 *
 * Použití:
 *   V adresáři SQL: php ..\BuildRelease.php BuildListDb.txt Vystup00.sql [maxBajtů]
 *   V adresáři PHP: php ..\BuildRelease.php BuildListPhp.txt Vystup00.txt [maxBajtů]
 * =============================================================================
 *
 * SHRNUTÍ POSTUPU (KDE JSME SKONČILI):
 * - Direktiva include= nyní podporuje i souborové masky (*, ?, [...]) pomocí
 *   metody resolveIncludeTargets() s přirozeným řazením natcasesort() a
 *   respektováním aktuálního lokálního adresáře (cd=).
 * - Zachováno povolení opakovaného sekvenčního vložení téhož manifestu (např.
 *   společného jádra vícekrát v hlavním manifestu nebo po změně output=),
 *   zatímco jakákoli přímá či nepřímá rekurze (včetně zachycení sebe sama
 *   maskou) je zachycena zásobníkem $activeManifestStack a ohlášena červeným
 *   varováním (ConsoleStyle::WarningRed).
 * - Výpisy vstupu a návratu pro vkládaný manifest byly přesunuty do metody
 *   processManifestFile() až za kontrolu cyklu a hloubky vnoření, aby log
 *   zůstal přehledný i při zachycení cyklu v masce.
 * - Při ruční změně výstupu direktivou output= se resetuje registr
 *   $this->processedFiles (vložené i vyloučené soubory přes exclude=), takže
 *   každá verze sestavovaná v jednom manifestu začíná s čistým seznamem.
 * - Doplněna podpora lokální direktivy cd=<cesta> (platí pouze uvnitř souboru,
 *   ve kterém je uvedena; každý includovaný manifest začíná ve svém vlastním
 *   adresáři), odstranění UTF-8 BOM z prvního řádku manifestu a metoda
 *   formatDisplayPath() pro čitelné relativní cesty v hlavičkách výstupu.
 * - Zachována kontrola znaků cyrilice, normalizace konců řádků na LF, chytré
 *   doplňování SQL oddělovače GO i deterministické časové značky přes touch().
 *
 * CO ZBÝVÁ DOŘEŠIT V DALŠÍM KROKU:
 * 1. Zvážit krátký retry pouze při selhání unlink() (pokud by výstupní soubor
 *    na Windows dočasně držel antivirus nebo synchronizační klient).
 * 2. Volitelně doplnit CLI přepínač (např. --warning-style=red) pro volbu barvy
 *    varování bez zásahu do konstanty ReleaseBuilder::WARNING_STYLE.
 * 3. Pokud by se v budoucnu vyskytly prázdné .sql soubory (jen komentáře nebo
 *    prázdné řádky), rozhodnout, zda má smysl do nich doplňovat GO.
 * 4. Zvážit, zda bude někdy potřeba rozlišit lokální 'return;' (ukončí pouze
 *    aktuální includovaný manifest) od případného globálního 'exit;' (ukončí
 *    celý build napříč všemi vnořenými manifesty).
 * =============================================================================
 */

declare(strict_types=1);

/**
 * Dostupné ANSI styly pro výpis do konzole.
 */
enum ConsoleStyle: string
{
	case Default            = '';
	case WarningRed         = "\033[1;31m";     // Tučné červené písmo na výchozím pozadí
	case WarningRedOnYellow = "\033[1;31;103m"; // Tučné červené písmo na jasně žlutém pozadí
	case WarningDarkYellow  = "\033[1;31;43m";  // Tučné červené písmo na tmavším žlutém pozadí
	case Error              = "\033[1;97;41m";  // Tučné bílé písmo na červeném pozadí
}

/**
 * Správce konzolového výstupu s bezpečnou podporou ANSI barev na Windows i Unixu.
 */
final readonly class ConsoleOutput
{
	private const string ANSI_RESET = "\033[0m";                           // Reset barvy a stylu písma na výchozí

	/** @var resource */
	private mixed $stdout;                                                 // Standardní výstupní proud

	/** @var resource */
	private mixed $stderr;                                                 // Chybový výstupní proud

	public function __construct(mixed $stdout = null, mixed $stderr = null)
	{
		$resolvedStdout = $stdout ?? (defined('STDOUT') ? STDOUT : fopen('php://stdout', 'wb'));
		$resolvedStderr = $stderr ?? (defined('STDERR') ? STDERR : fopen('php://stderr', 'wb'));

		if (!is_resource($resolvedStdout) || !is_resource($resolvedStderr)) {
			throw new RuntimeException('Nepodařilo se inicializovat výstupní proudy konzole.');
		}

		$this->stdout = $resolvedStdout;
		$this->stderr = $resolvedStderr;
	}

	/**
	 * Zapíše text na standardní výstup bez automatického odřádkování.
	 */
	public function write(string $text): void
	{
		fwrite($this->stdout, $text);
	}

	/**
	 * Zapíše řádek na standardní výstup.
	 */
	public function writeln(string $text = ''): void
	{
		fwrite($this->stdout, $text . PHP_EOL);
	}

	/**
	 * Vypíše barevně zvýrazněné varování na STDERR.
	 * Odřádkování je záměrně mimo ANSI sekvenci, aby se pozadí nerozlilo na další řádek.
	 */
	public function warning(
		string $message,
		ConsoleStyle $style = ConsoleStyle::WarningRedOnYellow,
		bool $leadingNewline = true,
	): void {
		fflush($this->stdout);                                             // Vyprázdnění STDOUT před zápisem na STDERR
		$prefix    = $leadingNewline ? PHP_EOL : '';                       // Odsazení od předchozího řádku teček
		$formatted = $this->format($message, $style, $this->stderr);       // Aplikace barvy jen při podpoře ANSI

		fwrite($this->stderr, $prefix . $formatted . PHP_EOL);
	}

	/**
	 * Vypíše barevně zvýrazněnou chybu na STDERR.
	 */
	public function error(string $message, bool $leadingNewline = false): void
	{
		fflush($this->stdout);                                             // Vyprázdnění STDOUT před zápisem chyby
		$prefix    = $leadingNewline ? PHP_EOL : '';                       // Volitelné oddělení od průběžného výpisu
		$formatted = $this->format($message, ConsoleStyle::Error, $this->stderr);

		fwrite($this->stderr, $prefix . $formatted . PHP_EOL);
	}

	/**
	 * Obalí text ANSI kódy pouze tehdy, pokud cílový proud barvy skutečně podporuje.
	 */
	private function format(string $text, ConsoleStyle $style, mixed $stream): string
	{
		if ($style === ConsoleStyle::Default || !$this->supportsColor($stream)) {
			return $text;
		}

		return $style->value . $text . self::ANSI_RESET;
	}

	/**
	 * Ověří podporu ANSI barev na daném proudu včetně respektování proměnné NO_COLOR.
	 */
	private function supportsColor(mixed $stream): bool
	{
		if (!is_resource($stream)) {
			return false;
		}

		$noColor = getenv('NO_COLOR');                                     // Respektuje standard https://no-color.org/
		if ($noColor !== false && $noColor !== '') {
			return false;
		}

		if (!stream_isatty($stream)) {                                     // Při přesměrování do souboru/roury barvy vypneme
			return false;
		}

		if (function_exists('sapi_windows_vt100_support')) {               // Aktivace VT100 sekvencí v konzoli Windows
			return sapi_windows_vt100_support($stream, true);
		}

		return true;
	}
}

/**
 * Hlavní sestavovač textových balíčků (.sql / .php) podle manifestu.
 */
final class ReleaseBuilder
{
	private const string VERSION                       = '2026-12-02';                  // Verze nástroje uváděná v hlavičce výstupu
	private const ConsoleStyle WARNING_STYLE           = ConsoleStyle::WarningRedOnYellow; // Styl obecných varování (azbuka, masky...)
	private const ConsoleStyle DIRECTIVE_WARNING_STYLE = ConsoleStyle::WarningRed;      // Červený styl pro chyby direktiv cd/include
	private const string UTF8_BOM                      = "\xEF\xBB\xBF";                // UTF-8 Byte Order Mark pro SSMS a editory
	private const int TIMESTAMP_STEP_SECONDS           = 2;                             // Rozestup mtime pro spolehlivé třídění (i FAT32/ZIP)
	private const int MAX_CYRILLIC_WARNINGS            = 5;                             // Maximální počet vypsaných řádků s cyrilicí na soubor
	private const int MAX_INCLUDE_DEPTH                = 32;                            // Pojistka maximální hloubky vnoření include

	private readonly string $initialWorkingDir;                            // Výchozí pracovní adresář při spuštění skriptu

	/** @var resource|null */
	private mixed $outHandle        = null;                                // Handle aktuálně otevřeného výstupního souboru
	private int $fileCount          = 0;                                   // Počet vložených souborů v aktuálním výstupu
	private int $convertedCount     = 0;                                   // Počet souborů zkonvertovaných z Windows-1250
	private int $currentOutputBytes = 0;                                   // Aktuální velikost otevřeného výstupu v bajtech
	private int $autoPartIndex      = 0;                                   // Počítadlo automaticky odlomených částí (01, 02...)

	/** @var array<string, true> */
	private array $processedFiles      = [];                               // Registr vložených nebo vyloučených souborů pro aktuální výstupní sadu

	/** @var list<string> */
	private array $generatedFiles      = [];                               // Pořadí vytvořených výstupních souborů pro touch()

	/** @var array<string, string> */
	private array $activeManifestStack = [];                               // Zásobník aktivní větve vnořených manifestů proti rekurzi

	public function __construct(
		private readonly ConsoleOutput $console,
		private readonly string $manifestFile,
		private string $outputFile,
		private int $maxOutputBytes,
	) {
		$this->maxOutputBytes    = max(0, $this->maxOutputBytes);          // Zajištění nezáporného limitu velikosti
		$cwd                     = getcwd();                               // Zachycení původního pracovního adresáře procesu
		$this->initialWorkingDir = ($cwd !== false) ? $cwd : '.';
	}

	public function __destruct()
	{
		if (is_resource($this->outHandle)) {                               // Bezpečné uzavření souboru při neočekávaném ukončení
			fclose($this->outHandle);
			$this->outHandle = null;
		}
	}

	/**
	 * Spustí zpracování manifestu a vrátí návratový kód procesu (0 = OK, 1 = chyba).
	 */
	public function run(): int
	{
		$this->console->writeln('----------------------------------------------------------');
		$this->console->writeln("Ramses / BCM Osiris Auto-Deploy Build ({$this->manifestFile})");
		$this->console->writeln('----------------------------------------------------------');

		if ($this->manifestFile === '' || !is_file($this->manifestFile) || !is_readable($this->manifestFile)) {
			$this->console->error("[CHYBA] Soubor manifestu '{$this->manifestFile}' nebyl nalezen nebo jej nelze číst!");
			return 1;
		}

		$manifestRealPath = realpath($this->manifestFile);                 // Kanonická cesta ke kořenovému manifestu
		if ($manifestRealPath === false) {
			$this->console->error("[CHYBA] Nepodařilo se vyhodnotit cestu manifestu '{$this->manifestFile}'.");
			return 1;
		}

		if ($this->outputFile === '') {
			$this->console->error('[CHYBA] Nebyl zadán výstupní soubor (2. parametr příkazové řádky).');
			return 1;
		}

		$rootLines = $this->readManifestLines($manifestRealPath);          // Načtení před openOutput() chrání před smazáním starého výstupu
		if ($rootLines === null) {
			$this->console->error("[CHYBA] Nelze načíst obsah manifestu '{$this->manifestFile}'.");
			return 1;
		}

		try {
			if (!$this->openOutput()) {
				return 1;
			}

			if (!$this->processManifestFile($manifestRealPath, 0, $rootLines)) {
				return 1;
			}

			$this->closeOutput();
			return 0;
		} finally {
			if (is_resource($this->outHandle)) {                           // Uzavření handle před úpravou časů při předčasném konci
				fclose($this->outHandle);
				$this->outHandle = null;
			}
			$this->applySequentialTimestamps();                            // Nastavení rostoucích časů bez použití sleep()
		}
	}

	/**
	 * Zpracuje jeden soubor manifestu (kořenový nebo vložený přes include=).
	 * Každý manifest začíná ve svém vlastním adresáři a jeho případné cd= platí
	 * pouze lokálně pro tento soubor (po návratu se adresář nadřazeného nemění).
	 * Tentýž manifest může být vložen opakovaně v různých místech, ale nikdy rekurzivně.
	 *
	 * @param list<string>|null $preloadedLines Již načtené řádky kořenového manifestu
	 */
	private function processManifestFile(
		string $manifestRealPath,
		int $depth = 0,
		?array $preloadedLines = null,
	): bool {
		$displayManifest = $this->formatDisplayPath($manifestRealPath);    // Přehledná cesta manifestu pro výpis

		if ($depth > self::MAX_INCLUDE_DEPTH) {                            // Pojistka proti nadměrné hloubce vnoření
			$this->console->warning(
				"[VAROVANI] Prekrocena maximalni hloubka vnoreni include (" . self::MAX_INCLUDE_DEPTH . ") u souboru '{$displayManifest}', preskakuji.",
				self::DIRECTIVE_WARNING_STYLE,
			);
			return true;
		}

		$manifestKey = $this->normalizePathKey($manifestRealPath);         // Normalizovaný klíč pro detekci rekurze i na Windows
		if (isset($this->activeManifestStack[$manifestKey])) {
			$cycleChain = implode(' -> ', [...array_values($this->activeManifestStack), $displayManifest]);
			$this->console->warning(
				"[VAROVANI] Detekovano zacykleni direktivy include: {$cycleChain} (preskakuji).",
				self::DIRECTIVE_WARNING_STYLE,
			);
			return true;
		}

		$manifestLines = $preloadedLines ?? $this->readManifestLines($manifestRealPath);
		if ($manifestLines === null) {                                     // Selhání čtení vloženého manifestu řešíme varováním
			$this->console->warning(
				"[VAROVANI] Nelze nacist obsah vkladaneho manifestu '{$displayManifest}', preskakuji.",
				self::DIRECTIVE_WARNING_STYLE,
			);
			return true;
		}

		$this->activeManifestStack[$manifestKey] = $displayManifest;       // Zápis na zásobník aktivní větve volání

		if ($depth > 0) {
			$this->console->writeln("\n[INFO] Vkladam manifest (include): '{$displayManifest}'");
		}

		try {
			$currentDir = dirname($manifestRealPath);                      // Výchozí lokální adresář je vždy adresář daného manifestu

			foreach ($manifestLines as $index => $rawLine) {
				if ($index === 0 && str_starts_with($rawLine, self::UTF8_BOM)) {
					$rawLine = substr($rawLine, 3);                        // Odříznutí případného UTF-8 BOM na prvním řádku manifestu
				}

				$line = trim($rawLine);                                    // Oříznutí bílých znaků včetně případného CR

				if ($line === '') {                                        // Přeskočení řádků obsahujících jen mezery/taby
					continue;
				}

				if ($line === 'return;') {                                 // Předčasné ukončení aktuálního manifestu
					$this->console->writeln("\n[INFO] Narazeno na 'return;' v manifestu '{$displayManifest}', zpracovani souboru preruseno.");
					break;
				}

				if (str_starts_with($line, '#')) {                         // Komentářové řádky vyhodnocujeme před direktivami
					$this->console->write("\n\n{$line}");
					continue;
				}

				$directiveResult = $this->tryHandleDirective($line, $currentDir, $depth);
				if ($directiveResult === false) {                          // Fatální chyba při provádění direktivy (např. openOutput)
					return false;
				}
				if ($directiveResult === true) {                           // Řádek byl zpracován jako konfigurační direktiva
					continue;
				}

				if (!$this->processMask($line, $currentDir)) {             // Fatální chyba při zápisu nebo otevírání další části
					return false;
				}
			}

			if ($depth > 0) {
				$this->console->writeln("\n[INFO] Navrat z manifestu '{$displayManifest}'");
			}

			return true;
		} finally {
			unset($this->activeManifestStack[$manifestKey]);               // Odebrání ze zásobníku umožňuje opakované volání téhož manifestu
		}
	}

	/**
	 * Načte neprázdné řádky souboru manifestu bez zalomení řádků.
	 *
	 * @return list<string>|null
	 */
	private function readManifestLines(string $manifestPath): ?array
	{
		$readFlags = FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES;        // Čtení řádků manifestu bez prázdných řádků
		$lines     = file($manifestPath, $readFlags);

		return ($lines === false) ? null : $lines;
	}

	/**
	 * Zkusí zpracovat řádek jako direktivu (cd=, include=, output=, limit=, exclude=).
	 * Vrací: null = není direktiva, true = direktiva zpracována, false = fatální chyba.
	 */
	private function tryHandleDirective(string $line, string &$currentDir, int $depth): ?bool
	{
		$command = explode('=', $line, 2);                                 // Rozdělení na klíč a hodnotu direktivy
		if (count($command) !== 2) {
			return null;
		}

		$cmdKey = strtolower(trim($command[0]));                           // Case-insensitive název direktivy bez okolního whitespace
		$cmdVal = $this->unquoteValue(trim($command[1]));                  // Hodnota direktivy s podporou volitelných uvozovek

		if ($cmdKey === 'cd') {                                            // Lokální změna adresáře pro zbytek aktuálního manifestu
			if ($cmdVal === '') {
				$this->console->warning(
					"[VAROVANI] Direktiva 'cd=' ma prazdnou hodnotu, adresar zustava nezmenen.",
					self::DIRECTIVE_WARNING_STYLE,
				);
				return true;
			}

			$targetPath = $this->resolvePath($cmdVal, $currentDir);        // Vyhodnocení relativní i absolutní cesty
			$realDir    = realpath($targetPath);                           // Ověření existence a normalizace cesty

			if ($realDir === false || !is_dir($realDir)) {
				$this->console->warning(
					"[VAROVANI] Adresar pro direktivu 'cd={$cmdVal}' nebyl nalezen ('{$targetPath}'), adresar zustava nezmenen.",
					self::DIRECTIVE_WARNING_STYLE,
				);
				return true;
			}

			$currentDir = $realDir;                                        // Změna platí pouze pro aktuální manifest
			$displayDir = $this->formatDisplayPath($currentDir);
			$this->console->writeln("\n[INFO] Zmena adresare (cd): '{$displayDir}'");
			return true;
		}

		if ($cmdKey === 'include') {                                       // Vložení jiného souboru či masky manifestů
			if ($cmdVal === '') {
				$this->console->warning(
					"[VAROVANI] Direktiva 'include=' ma prazdnou hodnotu, ignoruji.",
					self::DIRECTIVE_WARNING_STYLE,
				);
				return true;
			}

			$targetPath   = $this->resolvePath($cmdVal, $currentDir);      // Respektuje předchozí cd= v aktuálním manifestu
			$includeFiles = $this->resolveIncludeTargets($cmdVal, $targetPath, $currentDir);
			if ($includeFiles === []) {
				return true;                                               // Varování už bylo vypsáno při vyhodnocení cílů
			}

			foreach ($includeFiles as $realInclude) {
				if (!$this->processManifestFile($realInclude, $depth + 1)) {
					return false;                                          // Fatální chyba při zápisu nebo otevírání výstupu
				}
			}

			return true;
		}

		if ($cmdKey === 'output') {                                        // Ruční přepnutí výstupního souboru (nová verze balíčku)
			if ($cmdVal === '') {
				$this->console->warning("[VAROVANI] Direktiva 'output=' ma prazdnou hodnotu, ignoruji.", self::WARNING_STYLE);
				return true;
			}

			$this->closeOutput();
			$this->outputFile     = $this->resolveOutputPath($cmdVal, $currentDir); // Respektuje aktuální cd= pro relativní výstup
			$this->autoPartIndex  = 0;                                     // Reset počítadla automaticky dělených částí
			$this->processedFiles = [];                                    // Reset vložených i vyloučených souborů pro novou verzi
			$this->console->writeln("\nZmena vystupniho souboru na '{$this->outputFile}' (reset pocitadla i seznamu zpracovanych/vyloucenych souboru)");
			return $this->openOutput();
		}

		if ($cmdKey === 'limit') {                                         // Změna maximální velikosti výstupního souboru
			$this->maxOutputBytes = max(0, (int)$cmdVal);                  // Nastavení nového limitu v bajtech
			$limitText            = ($this->maxOutputBytes === 0) ? 'bez limitu (0 B)' : "{$this->maxOutputBytes} B";
			$this->console->writeln("\n[INFO] Nastaven novy limit velikosti vystupniho souboru: {$limitText}");
			return true;
		}

		if ($cmdKey === 'exclude') {                                       // Vyloučení souborů podle masky
			$resolvedMask  = $this->resolvePath($cmdVal, $currentDir);     // Respektuje aktuální cd= pro relativní masku
			$excludedFiles = glob($resolvedMask);                          // Vyhledání souborů odpovídajících masce
			$excludedCount = 0;                                            // Počítadlo vyloučených souborů

			if ($excludedFiles !== false) {
				foreach ($excludedFiles as $exFile) {
					if (!is_file($exFile)) {
						continue;
					}

					$realPath = realpath($exFile);                         // Kanonická absolutní cesta souboru
					if ($realPath !== false) {
						$fileKey = $this->normalizePathKey($realPath);     // Stabilní klíč souboru (na Windows case-insensitive)
						if (!isset($this->processedFiles[$fileKey])) {
							$this->processedFiles[$fileKey] = true;        // Označení souboru jako vyloučeného
							$excludedCount++;
						}
					}
				}
			}

			$this->console->writeln("\n[INFO] Vylouceno {$excludedCount} souboru dle masky '{$cmdVal}'");
			return true;
		}

		return null;                                                       // Neznámý text s '=' zpracujeme jako masku souboru
	}

	/**
	 * Vyhodnotí cílový soubor nebo masku pro direktivu include= a vrátí kanonické
	 * cesty seřazené přes natcasesort(). Při nenalezení vypíše červené varování.
	 *
	 * @return list<string>
	 */
	private function resolveIncludeTargets(string $rawPattern, string $targetPath, string $currentDir): array
	{
		$hasWildcards = (strpbrk($rawPattern, '*?[') !== false);           // Rozlišení přímé cesty od souborové masky

		if (!$hasWildcards) {
			$realInclude = realpath($targetPath);                          // Kanonická cesta ke konkrétnímu souboru
			if ($realInclude === false || !is_file($realInclude) || !is_readable($realInclude)) {
				$this->console->warning(
					"[VAROVANI] Soubor pro direktivu 'include={$rawPattern}' nebyl nalezen nebo jej nelze cist ('{$targetPath}'), preskakuji.",
					self::DIRECTIVE_WARNING_STYLE,
				);
				return [];
			}

			return [$realInclude];
		}

		$matched = glob($targetPath);                                      // Expanze masky vůči aktuálnímu adresáři manifestu
		if ($matched === false || count($matched) === 0) {
			$displayDir = $this->formatDisplayPath($currentDir);
			$this->console->warning(
				"[VAROVANI] Zadne soubory manifestu nenalezeny pro masku 'include={$rawPattern}' (adresar: '{$displayDir}'), preskakuji.",
				self::DIRECTIVE_WARNING_STYLE,
			);
			return [];
		}

		natcasesort($matched);                                             // Přirozené abecední seřazení nalezených manifestů
		$resolvedFiles = [];

		foreach ($matched as $matchedPath) {
			if (!is_file($matchedPath)) {                                  // Adresáře zachycené maskou přeskočíme
				continue;
			}

			$realInclude = realpath($matchedPath);
			if ($realInclude === false || !is_readable($realInclude)) {
				$displayBad = $this->formatDisplayPath($matchedPath);
				$this->console->warning(
					"[VAROVANI] Vkladany manifest '{$displayBad}' z masky 'include={$rawPattern}' nelze cist, preskakuji.",
					self::DIRECTIVE_WARNING_STYLE,
				);
				continue;
			}

			$resolvedFiles[] = $realInclude;
		}

		if ($resolvedFiles === []) {                                       // Maska zachytila pouze adresáře a žádný soubor
			$displayDir = $this->formatDisplayPath($currentDir);
			$this->console->warning(
				"[VAROVANI] Zadne soubory manifestu nenalezeny pro masku 'include={$rawPattern}' (adresar: '{$displayDir}'), preskakuji.",
				self::DIRECTIVE_WARNING_STYLE,
			);
		}

		return $resolvedFiles;
	}

	/**
	 * Vyhledá a vloží všechny soubory odpovídající masce v kontextu zadaného adresáře.
	 */
	private function processMask(string $mask, string $currentDir): bool
	{
		$resolvedMask = $this->resolvePath($mask, $currentDir);            // Expanze relativní masky vůči aktuálnímu adresáři manifestu
		$files        = glob($resolvedMask);                               // Vyhledání odpovídajících souborů

		if ($files === false || count($files) === 0) {                     // Masce neodpovídá žádný soubor
			$displayDir = $this->formatDisplayPath($currentDir);
			$this->console->warning(
				"[VAROVANI] Zadne soubory nenalezeny pro polozku/masku: '{$mask}' (adresar: '{$displayDir}')",
				self::WARNING_STYLE,
			);
			return true;
		}

		natcasesort($files);                                               // Přirozené abecední seřazení souborů
		$this->console->write("\n{$mask} ");                               // Výpis zpracovávané masky

		foreach ($files as $file) {
			if (!is_file($file)) {                                         // Zpracujeme pouze běžné soubory
				continue;
			}

			$realPath = realpath($file);                                   // Kanonická absolutní cesta k souboru
			if ($realPath === false) {
				continue;
			}

			$fileKey = $this->normalizePathKey($realPath);                 // Stabilní klíč souboru (na Windows case-insensitive)
			if (isset($this->processedFiles[$fileKey])) {
				continue;                                                  // Přeskočení již vloženého či vyloučeného souboru
			}

			$displayFile       = $this->formatDisplayPath($realPath);      // Přehledná cesta pro hlavičky a varování
			$normalizedContent = $this->readAndNormalizeContent($realPath, $displayFile);
			if ($normalizedContent === null) {                             // Soubor nešlo načíst; varování už bylo vypsáno
				continue;
			}

			$this->console->write('.');                                    // Indikace reálně vloženého souboru

			$cleanContent = "-- Následující kód je zkopírován ze souboru {$displayFile}:\n--------\n" . $normalizedContent;
			$separator    = $this->buildFileSeparator($displayFile, $normalizedContent);
			$footer       = "{$separator}-------- Konec souboru {$displayFile}\n\n--------\n";

			$fullEntry  = $cleanContent . $footer;                         // Celý záznam souboru s čistými LF konci řádků
			$entryBytes = strlen($fullEntry);                              // Velikost záznamu v bajtech

			if (
				$this->maxOutputBytes > 0
				&& $this->fileCount > 0
				&& ($this->currentOutputBytes + $entryBytes) > $this->maxOutputBytes
			) {
				$this->closeOutput();
				$this->autoPartIndex++;                                    // Posun indexu další části (registr processedFiles zachován)
				$this->outputFile = $this->getNextOutputFilename($this->outputFile, $this->autoPartIndex);
				$this->console->writeln("\n[INFO] Prekrocen limit {$this->maxOutputBytes} B, automaticke prepnuti na '{$this->outputFile}'");

				if (!$this->openOutput()) {
					return false;
				}
			}

			if ($this->maxOutputBytes > 0 && ($this->currentOutputBytes + $entryBytes) > $this->maxOutputBytes) {
				$this->console->warning(
					"[VAROVANI] Samotny soubor '{$displayFile}' ({$entryBytes} B) prekracuje nastaveny limit {$this->maxOutputBytes} B!",
					self::WARNING_STYLE,
				);
			}

			if (!$this->writeOutput($fullEntry)) {
				return false;
			}

			$this->currentOutputBytes       += $entryBytes;                // Přičtení zapsaných bajtů
			$this->processedFiles[$fileKey]  = true;                       // Zápis do registru zpracovaných souborů
			$this->fileCount++;                                            // Zvýšení počtu vložených souborů
		}

		return true;
	}

	/**
	 * Odstraní případné obalující párové uvozovky ("..." nebo '...') kolem hodnoty direktivy.
	 */
	private function unquoteValue(string $value): string
	{
		$length = strlen($value);
		if ($length >= 2) {
			$first = $value[0];
			$last  = $value[$length - 1];
			if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
				return trim(substr($value, 1, -1));                        // Vrácení vnitřní hodnoty bez uvozovek
			}
		}

		return $value;
	}

	/**
	 * Ověří, zda je cesta absolutní (podporuje Windows disky, UNC i Unixový kořen).
	 */
	private function isAbsolutePath(string $path): bool
	{
		if ($path === '') {
			return false;
		}

		if (str_starts_with($path, '/') || str_starts_with($path, '\\')) { // Unixový kořen, root-relative nebo UNC cesta
			return true;
		}

		return preg_match('/\A[A-Za-z]:/', $path) === 1;                   // Cesta s určením písmena disku na Windows (např. C:\...)
	}

	/**
	 * Spojí relativní cestu s bázovým adresářem; absolutní cestu ponechá beze změny.
	 */
	private function resolvePath(string $path, string $baseDir): string
	{
		if ($this->isAbsolutePath($path)) {
			return $path;
		}

		return rtrim($baseDir, "/\\") . DIRECTORY_SEPARATOR . $path;
	}

	/**
	 * Vyřeší cílovou cestu pro direktivu output=. Pokud je cesta relativní a aktivní
	 * adresář odpovídá výchozímu adresáři skriptu, zachová přehledný původní zápis.
	 */
	private function resolveOutputPath(string $outputValue, string $currentDir): string
	{
		if ($this->isAbsolutePath($outputValue)) {
			return $outputValue;
		}

		if ($this->normalizePathKey($currentDir) === $this->normalizePathKey($this->initialWorkingDir)) {
			return $outputValue;                                           // Zachování původního relativního názvu v aktuální složce
		}

		return $this->resolvePath($outputValue, $currentDir);
	}

	/**
	 * Vytvoří stabilní klíč cesty pro porovnávání a detekci cyklů (na Windows case-insensitive).
	 */
	private function normalizePathKey(string $path): string
	{
		$normalized = rtrim(str_replace('\\', '/', $path), '/');
		if (PHP_OS_FAMILY === 'Windows') {
			return strtolower($normalized);
		}

		return $normalized;
	}

	/**
	 * Převede absolutní cestu na čitelnou relativní cestu vůči výchozímu adresáři spuštění,
	 * pokud leží na stejném svazku; jinak vrátí původní absolutní cestu.
	 */
	private function formatDisplayPath(string $absolutePath): string
	{
		if (str_starts_with($absolutePath, '\\\\') || str_starts_with($this->initialWorkingDir, '\\\\')) {
			return $absolutePath;                                          // UNC cesty zobrazujeme v původním tvaru
		}

		$baseNorm   = rtrim(str_replace('\\', '/', $this->initialWorkingDir), '/');
		$targetNorm = rtrim(str_replace('\\', '/', $absolutePath), '/');

		$baseParts   = array_values(array_filter(explode('/', $baseNorm), static fn(string $part): bool => $part !== ''));
		$targetParts = array_values(array_filter(explode('/', $targetNorm), static fn(string $part): bool => $part !== ''));

		if (count($baseParts) === 0 || count($targetParts) === 0) {
			return $absolutePath;
		}

		$isWindows    = (PHP_OS_FAMILY === 'Windows');
		$commonLength = 0;
		$maxCommon    = min(count($baseParts), count($targetParts));

		while ($commonLength < $maxCommon) {
			$equal = $isWindows
				? (strcasecmp($baseParts[$commonLength], $targetParts[$commonLength]) === 0)
				: ($baseParts[$commonLength] === $targetParts[$commonLength]);

			if (!$equal) {
				break;
			}
			$commonLength++;
		}

		if ($isWindows && $commonLength === 0) {                           // Jiný disk (např. F: vs D:) nelze vyjádřit relativně
			return $absolutePath;
		}

		$upCount       = count($baseParts) - $commonLength;
		$relativeParts = array_merge(
			array_fill(0, $upCount, '..'),
			array_slice($targetParts, $commonLength),
		);

		return (count($relativeParts) === 0) ? '.' : implode('/', $relativeParts);
	}

	/**
	 * Bezpečně načte textový soubor, odstraní UTF-8 BOM, převede případné
	 * Windows-1250 do UTF-8, sjednotí konce řádků na LF (odstraní všechny CR)
	 * a upozorní na případný nechtěný výskyt znaků cyrilice (azbuky).
	 * Při chybě čtení vypíše barevné varování a vrátí null.
	 */
	private function readAndNormalizeContent(string $filePath, string $displayPath): ?string
	{
		$content = file_get_contents($filePath);                           // Přečtení obsahu souboru
		if ($content === false) {
			$this->console->warning(
				"[VAROVANI] Nelze precist soubor '{$displayPath}', bude preskocen.",
				self::WARNING_STYLE,
			);
			return null;
		}

		if (str_starts_with($content, self::UTF8_BOM)) {                   // Odříznutí případného UTF-8 BOM na začátku
			$content = substr($content, 3);
		}

		if (!mb_check_encoding($content, 'UTF-8')) {                       // Pokud soubor není platný UTF-8, převedeme z CP1250
			$converted = iconv('WINDOWS-1250', 'UTF-8', $content);
			if ($converted === false) {
				$this->console->warning(
					"[VAROVANI] Konverze souboru '{$displayPath}' z WINDOWS-1250 do UTF-8 selhala, pouzit puvodni obsah.",
					self::WARNING_STYLE,
				);
			} else {
				$content = $converted;
				$this->convertedCount++;                                   // Evidence zkonvertovaných souborů pro souhrn
			}
		}

		$normalized = str_replace(["\r\n", "\r"], "\n", $content);         // Sjednocení CRLF i samostatného CR na LF
		$this->warnOnCyrillicCharacters($displayPath, $normalized);        // Kontrola na nechtěné znaky cyrilice (azbuky)
		return $normalized;                                                // Vrácení normalizovaného obsahu souboru
	}

	/**
	 * Zkontroluje normalizovaný UTF-8 obsah na výskyt znaků cyrilice (azbuky).
	 * Při nálezu vypíše barevné varování s přesným číslem řádku a ukázkou slov.
	 */
	private function warnOnCyrillicCharacters(string $filePath, string $normalizedContent): void // Kontrola výskytu cyrilice
	{
		if (preg_match('/\p{Cyrillic}/u', $normalizedContent) !== 1) {     // Rychlý návrat, pokud soubor cyrilici neobsahuje
			return;
		}

		$lines    = explode("\n", $normalizedContent);                     // Rozdělení obsahu na jednotlivé řádky
		$reported = 0;                                                     // Počitadlo vypsaných varování pro tento soubor
		$extra    = 0;                                                     // Počet dalších řádků s cyrilicí nad limit

		foreach ($lines as $idx => $lineText) {                            // Průchod řádky souboru pro určení čísla řádku
			if (preg_match('/\p{Cyrillic}/u', $lineText) !== 1) {          // Přeskočení řádků bez cyrilice
				continue;
			}

			if ($reported >= self::MAX_CYRILLIC_WARNINGS) {                // Omezení počtu varování na jeden soubor
				$extra++;                                                  // Zapamatování počtu potlačených řádků
				continue;
			}

			$lineNo  = $idx + 1;                                           // Číslo řádku v původním souboru (od 1)
			$matches = [];                                                 // Pole zachycených slov obsahujících cyrilici
			preg_match_all('/[\p{L}\p{N}_]*\p{Cyrillic}[\p{L}\p{N}_]*/u', $lineText, $matches); // Extrakce dotčených slov
			$words  = array_values(array_unique($matches[0] ?? []));       // Unikátní seznam slov s cyrilicí na řádku
			$sample = implode(', ', array_slice($words, 0, 4));            // Ukázka nejvýše 4 slov z řádku

			$this->console->warning(
				"[VAROVANI] Nalezena azbuka (cyrilice) v souboru '{$filePath}' na radku {$lineNo}: {$sample}",
				self::WARNING_STYLE,
			);                                                             // Výpis barevného varování na STDERR
			$reported++;                                                   // Zvýšení počitadla vypsaných varování
		}

		if ($extra > 0) {                                                  // Doplňková informace o dalších řádcích nad limit
			$this->console->warning(
				"[VAROVANI] V souboru '{$filePath}' bylo nalezeno dalsich {$extra} radku se znaky cyrilice.",
				self::WARNING_STYLE,
				false,
			);                                                             // Souhrnné varování bez prázdného řádku navíc
		}
	}

	/**
	 * Sestaví oddělovač za obsahem souboru. Pro SQL soubory přidá dávkový oddělovač GO
	 * pouze tehdy, pokud už soubor příkazem GO nekončí.
	 */
	private function buildFileSeparator(string $file, string $normalizedContent): string
	{
		if (!str_ends_with(strtolower($file), '.sql')) {
			return "\n";                                                   // Pro ne-SQL soubory stačí zalomení řádku
		}

		if ($this->endsWithSqlGo($normalizedContent)) {                    // GO už v souboru je, nepřidáváme ho podruhé
			return str_ends_with($normalizedContent, "\n") ? "\n" : "\n\n";
		}

		return "\nGO\n\n";                                                 // Doplnění chybějícího oddělovače dávky
	}

	/**
	 * Ověří, zda normalizovaný SQL obsah (již bez znaků CR) končí samostatným příkazem GO.
	 * Zkoumá pouze poslední neprázdný řádek, takže je rychlý i pro velké SQL soubory.
	 */
	private function endsWithSqlGo(string $normalizedContent): bool
	{
		$trimmed = rtrim($normalizedContent, " \t\n");                     // Oříznutí koncových mezer, tabů a prázdných řádků
		if ($trimmed === '') {
			return false;
		}

		$lastNewlinePos = strrpos($trimmed, "\n");                         // Začátek posledního neprázdného řádku
		$lastLine       = ($lastNewlinePos === false)
			? $trimmed
			: substr($trimmed, $lastNewlinePos + 1);

		// Akceptuje samostatné GO (case-insensitive), volitelný počet opakování (GO 2) a komentář na témže řádku (-- ...)
		return preg_match('/\A[ \t]*GO(?:[ \t]+[1-9]\d*)?[ \t]*(?:--.*)?\z/i', $lastLine) === 1;
	}

	/**
	 * Vytvoří název dalšího výstupního souboru při překročení limitu bajtů.
	 * Odebere poslední 2 znaky z názvu souboru před příponou a nahradí je pořadovým číslem (01, 02...).
	 */
	private function getNextOutputFilename(string $currentFile, int $partIndex): string
	{
		$pathInfo = pathinfo($currentFile);                                // Rozklad cesty k výstupnímu souboru
		$dirName  = (string)($pathInfo['dirname'] ?? '');                  // Adresář výstupního souboru
		$dir      = ($dirName !== '.' && $dirName !== '') ? $dirName . DIRECTORY_SEPARATOR : '';
		$filename = (string)($pathInfo['filename'] ?? '');                 // Název souboru bez přípony
		$ext      = isset($pathInfo['extension']) ? '.' . $pathInfo['extension'] : '';

		$baseName = (mb_strlen($filename, 'UTF-8') >= 2)
			? mb_substr($filename, 0, -2, 'UTF-8')
			: $filename;                                                   // Oříznutí posledních 2 znaků

		return $dir . $baseName . sprintf('%02d', $partIndex) . $ext;      // Složení nového názvu s pořadovým číslem
	}

	/**
	 * Otevře nový výstupní soubor, zapíše UTF-8 BOM + hlavičku a inicializuje počítadlo bajtů.
	 */
	private function openOutput(): bool
	{
		if (file_exists($this->outputFile) && !unlink($this->outputFile)) {
			$this->console->error("[CHYBA] Nelze smazat predchozi vystupni soubor '{$this->outputFile}'.", true);
			return false;
		}

		$handle = fopen($this->outputFile, 'wb');                          // Otevření výstupního souboru pro binární zápis
		if ($handle === false) {
			$this->console->error("[CHYBA] Nelze vytvorit vystupni soubor '{$this->outputFile}'.", true);
			return false;
		}

		$this->outHandle = $handle;
		$this->console->writeln("Sestavuji skript '{$this->outputFile}'...\n");

		$outputBaseName = basename($this->outputFile);                     // Skutečný název aktuálně sestavovaného souboru
		$dateStr        = date('Y-m-d H:i');                               // Aktuální datum a čas sestavení
		$hostStr        = (string)gethostname();                           // Název počítače, na kterém probíhá build

		$header  = "/* ==========================================\n";      // Začátek hlavičky souboru
		$header .= " * {$outputBaseName} Auto-Deploy Build v. " . self::VERSION . "\n"; // Název výstupu a verze nástroje
		$header .= " * Tento soubor obsahuje zdrojové soubory předávané AI na začátku chatu\n";
		$header .= " * Datum vygenerování: {$dateStr}\n";                  // Časová značka vygenerování
		$header .= " * Počítač: {$hostStr}\n";                             // Identifikace počítače
		$header .= " * Kontrola kódování UTF-8 😊 (Příšerně žluťoučký kůň úpěl ďábelské ódy)\n";
		$header .= " * ========================================== */\n\n--------\n";

		$initialData = self::UTF8_BOM . $header;
		if (!$this->writeOutput($initialData)) {
			return false;
		}

		$this->currentOutputBytes = strlen($initialData);                  // Inicializace počítadla zapsaných bajtů
		return true;
	}

	/**
	 * Bezpečně zapíše řetězec do aktuálního výstupního souboru s kontrolou kompletnosti zápisu.
	 */
	private function writeOutput(string $data): bool
	{
		if (!is_resource($this->outHandle)) {
			$this->console->error("[CHYBA] Vystupni soubor '{$this->outputFile}' neni otevren pro zapis.", true);
			return false;
		}

		$written = fwrite($this->outHandle, $data);                        // Kontrola chyb zápisu (např. plný disk)
		if ($written === false || $written !== strlen($data)) {
			$this->console->error("[CHYBA] Selhal zapis do vystupniho souboru '{$this->outputFile}'.", true);
			return false;
		}

		return true;
	}

	/**
	 * Uzavře aktuální výstupní soubor, zaregistruje jej pro nastavení času a vynuluje počítadla.
	 */
	private function closeOutput(): void
	{
		if (is_resource($this->outHandle)) {
			fclose($this->outHandle);
			$this->outHandle = null;
			$this->registerGeneratedFile($this->outputFile);               // Registrace uzavřeného souboru pro sekvenční mtime
		}

		$convertedInfo = ($this->convertedCount > 0)
			? ", z toho {$this->convertedCount} konvertovano z CP1250"
			: '';

		$this->console->writeln("\n==========================================================");
		$this->console->writeln("HOTOVO! Bylo spojeno {$this->fileCount} souboru do '{$this->outputFile}' ({$this->currentOutputBytes} B{$convertedInfo}).");
		$this->console->writeln('==========================================================');

		$this->fileCount          = 0;                                     // Vynulování počtu souborů
		$this->convertedCount     = 0;                                     // Vynulování počtu konverzí
		$this->currentOutputBytes = 0;                                     // Vynulování počtu bajtů
	}

	/**
	 * Zaznamená cestu vytvořeného výstupního souboru v pořadí posledního zápisu.
	 */
	private function registerGeneratedFile(string $filePath): void
	{
		$existingIndex = array_search($filePath, $this->generatedFiles, true);
		if ($existingIndex !== false) {                                    // Při opakovaném přepisu přesuneme soubor na konec
			unset($this->generatedFiles[$existingIndex]);
			$this->generatedFiles = array_values($this->generatedFiles);
		}

		$this->generatedFiles[] = $filePath;
	}

	/**
	 * Nastaví všem vytvořeným výstupním souborům striktně rostoucí čas poslední změny
	 * s rozestupem 2 s směrem dozadu od aktuálního času, aby spolehlivě držely pořadí.
	 */
	private function applySequentialTimestamps(): void
	{
		$totalFiles = count($this->generatedFiles);
		if ($totalFiles <= 1) {                                            // Pro jediný soubor není třeba čas posouvat
			return;
		}

		$endTimestamp = time();                                            // Poslední soubor dostane přesný čas dokončení
		foreach ($this->generatedFiles as $index => $filePath) {
			$offsetSeconds = ($totalFiles - 1 - $index) * self::TIMESTAMP_STEP_SECONDS;
			$targetMtime   = $endTimestamp - $offsetSeconds;

			if (!touch($filePath, $targetMtime)) {
				$this->console->warning(
					"[VAROVANI] Nepodarilo se nastavit cas zmeny u souboru '{$filePath}'.",
					self::WARNING_STYLE,
				);
			}
		}
	}
}

if (PHP_SAPI !== 'cli') {                                                  // Ochrana před spuštěním mimo příkazovou řádku
	fwrite(STDERR, "[CHYBA] Tento skript lze spoustet pouze z prikazove radky (CLI).\n");
	exit(1);
}

$manifestFile   = (string)($argv[1] ?? '');                                // 1. povinný parametr: manifest
$outputFile     = (string)($argv[2] ?? '');                                // 2. povinný parametr: výstupní soubor
$maxOutputBytes = max(0, (int)($argv[3] ?? 0));                            // 3. volitelný parametr: limit velikosti v bajtech

$console = new ConsoleOutput();
$builder = new ReleaseBuilder($console, $manifestFile, $outputFile, $maxOutputBytes);

exit($builder->run());