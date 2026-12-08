<?php

declare(strict_types=1);

namespace App\Support\ImportWordPress\Oglinda;

use App\Support\ImportWordPress\EroareImport;

/**
 * Cititorul STRICT al bucăților SQL ale exportului de pe găzduirea veche (deploy/gazda-veche/exporta.php; docs/MAGAZIN-WC.md, „M”).
 * Site-ul vechi poate fi compromis, deci textul exportului e de neîncredere: nimic din el nu ajunge la server așa cum e scris.
 *
 *  - `CREATE TABLE` se desface pe o gramatică închisă (coloanele cu tipurile din TIPURI, setul de caractere, colația, NULL, DEFAULT
 *    cu un literal sau CURRENT_TIMESTAMP, ON UPDATE CURRENT_TIMESTAMP, AUTO_INCREMENT, cheile PRIMARY/UNIQUE/KEY/FULLTEXT, opțiunile
 *    ENGINE, CHARSET, COLLATE, ROW_FORMAT) și se SCRIE DIN NOU de aici (`ddl()`), fără comentarii; orice altceva (o coloană calculată,
 *    o cheie străină, DATA DIRECTORY, CONNECTION, UNION, partițiile, un comentariu `/*!…*\/`, o a doua instrucțiune) e refuzat;
 *  - un rând de date e exact `INSERT INTO `<tabel>` (<coloanele exportului>) VALUES (<valori>);`, antetul comparat octet cu octet
 *    cu cel făcut aici din coloanele tabelului, iar fiecare valoare e NULL, un număr sau `X'<hexa>'`: nimic altceva.
 */
final class CititorSql
{
    /** Tipurile coloanelor primite (numele, fără parametri). */
    public const TIPURI = ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'decimal', 'numeric', 'float', 'double', 'real', 'bit',
        'char', 'varchar', 'binary', 'varbinary', 'tinytext', 'text', 'mediumtext', 'longtext', 'tinyblob', 'blob', 'mediumblob', 'longblob',
        'date', 'datetime', 'timestamp', 'time', 'year', 'enum', 'set', 'json'];

    /** Tipurile numerice: valorile lor ies ca numere (exportatorul, valoare()). */
    public const NUMERICE = ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'decimal', 'numeric', 'float', 'double', 'real'];

    public const MOTOARE = ['innodb', 'myisam', 'aria'];

    public const FORMATE_RAND = ['dynamic', 'compact', 'compressed', 'redundant', 'page', 'fixed', 'default'];

    /** @var list<array{0: string, 1: string}> */
    private array $j = [];
    private int $i = 0;

    /**
     * Desface un `CREATE TABLE` (textul bucății 0000, fără comentariul de pe primul rând).
     *
     * @return array{tabel: string, coloane: list<array<string, mixed>>, chei: list<array{fel: string, nume: ?string, coloane: list<array{0: string, 1: ?int}>}>, motor: string, charset: ?string, colatie: ?string, format: ?string}
     */
    public static function creare(string $text): array
    {
        $c = new self();
        $c->j = self::jetoane($text);
        return $c->desfaCreare();
    }

    /**
     * Jetoanele: cuvinte, identificatori între backtick-uri, șiruri, numere și semnele `( ) , = ;`. Un comentariu (`--`, `#`, `/*`),
     * un caracter necunoscut sau un șir neînchis e o eroare.
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function jetoane(string $s): array
    {
        $rez = [];
        $n = strlen($s);
        $p = 0;
        while ($p < $n) {
            $ch = $s[$p];
            if (strpos(" \t\r\n", $ch) !== false) {
                $p++;
                continue;
            }
            if ($ch === '`') {
                $v = '';
                $p++;
                while (true) {
                    $q = strpos($s, '`', $p);
                    if ($q === false) {
                        throw new EroareImport('CREATE TABLE: un nume între backtick-uri nu se închide');
                    }
                    $v .= substr($s, $p, $q - $p);
                    if (($s[$q + 1] ?? '') === '`') {
                        $v .= '`';
                        $p = $q + 2;
                        continue;
                    }
                    $p = $q + 1;
                    break;
                }
                $rez[] = ['id', $v];
                continue;
            }
            if ($ch === "'") {
                $v = '';
                $p++;
                while (true) {
                    if ($p >= $n) {
                        throw new EroareImport('CREATE TABLE: un șir nu se închide');
                    }
                    $c = $s[$p];
                    if ($c === '\\') {
                        $u = $s[$p + 1] ?? '';
                        $v .= ['n' => "\n", 'r' => "\r", 't' => "\t", '0' => "\0", 'Z' => "\x1A"][$u] ?? $u;
                        $p += 2;
                        continue;
                    }
                    if ($c === "'") {
                        if (($s[$p + 1] ?? '') === "'") {
                            $v .= "'";
                            $p += 2;
                            continue;
                        }
                        $p++;
                        break;
                    }
                    $v .= $c;
                    $p++;
                }
                $rez[] = ['sir', $v];
                continue;
            }
            if (strpos('(),=;', $ch) !== false) {
                $rez[] = ['semn', $ch];
                $p++;
                continue;
            }
            if (preg_match('/\G-?[0-9]+(\.[0-9]+)?/', $s, $m, 0, $p) === 1) {
                $rez[] = ['nr', $m[0]];
                $p += strlen($m[0]);
                continue;
            }
            if (preg_match('/\G[A-Za-z_][A-Za-z0-9_]*/', $s, $m, 0, $p) === 1) {
                $rez[] = ['cuv', strtolower($m[0])];
                $p += strlen($m[0]);
                continue;
            }
            throw new EroareImport('CREATE TABLE: caracter nepermis „' . (ctype_print($ch) ? $ch : sprintf('\\x%02X', ord($ch))) . '” la poziția ' . $p);
        }
        return $rez;
    }

    /** @return array{0: string, 1: string} */
    private function ia(): array
    {
        if (!isset($this->j[$this->i])) {
            throw new EroareImport('CREATE TABLE: textul se termină prea devreme');
        }
        return $this->j[$this->i++];
    }

    private function vede(string $fel, ?string $v = null): bool
    {
        $x = $this->j[$this->i] ?? null;
        return $x !== null && $x[0] === $fel && ($v === null || $x[1] === $v);
    }

    private function cere(string $fel, ?string $v = null): string
    {
        $x = $this->ia();
        if ($x[0] !== $fel || ($v !== null && $x[1] !== $v)) {
            throw new EroareImport('CREATE TABLE: aștept ' . ($v ?? $fel) . ', am găsit „' . self::scurt($x[1]) . '”');
        }
        return $x[1];
    }

    private function poate(string $fel, string $v): bool
    {
        if ($this->vede($fel, $v)) {
            $this->i++;
            return true;
        }
        return false;
    }

    private static function scurt(string $v): string
    {
        return mb_substr(preg_replace('/[^\x20-\x7E]/', '?', $v) ?? '', 0, 40);
    }

    private static function identificator(string $v): string
    {
        if (preg_match('/^[A-Za-z0-9_]{1,64}$/', $v) !== 1) {
            throw new EroareImport('CREATE TABLE: nume nepermis „' . self::scurt($v) . '” (doar litere, cifre și „_”)');
        }
        return $v;
    }

    private static function numeSet(string $v): string
    {
        if (preg_match('/^[a-z0-9_]{1,64}$/', $v) !== 1) {
            throw new EroareImport('CREATE TABLE: set de caractere sau colație nepermise „' . self::scurt($v) . '”');
        }
        return $v;
    }

    /** @return array<string, mixed> */
    private function desfaCreare(): array
    {
        $this->cere('cuv', 'create');
        $this->cere('cuv', 'table');
        $tabel = self::identificator($this->cere('id'));
        $this->cere('semn', '(');
        $coloane = [];
        $chei = [];
        while (true) {
            if ($this->vede('id')) {
                $coloane[] = $this->coloana();
            } else {
                $chei[] = $this->cheie();
            }
            if ($this->poate('semn', ',')) {
                continue;
            }
            $this->cere('semn', ')');
            break;
        }
        $o = ['motor' => 'innodb', 'charset' => null, 'colatie' => null, 'format' => null];
        while ($this->i < count($this->j) && !$this->vede('semn', ';')) {
            $x = $this->cere('cuv');
            if ($x === 'default') {
                $x = $this->cere('cuv');
            }
            if ($x === 'character') {
                $this->cere('cuv', 'set');
                $x = 'charset';
            }
            $this->poate('semn', '=');
            $v = $this->ia();
            switch ($x) {
                case 'engine':
                    if (!in_array(strtolower($v[1]), self::MOTOARE, true)) {
                        throw new EroareImport('CREATE TABLE: motorul ' . self::scurt($v[1]) . ' nu e primit (InnoDB, MyISAM, Aria)');
                    }
                    $o['motor'] = strtolower($v[1]);
                    break;
                case 'charset':
                    $o['charset'] = self::numeSet(strtolower($v[1]));
                    break;
                case 'collate':
                    $o['colatie'] = self::numeSet(strtolower($v[1]));
                    break;
                case 'row_format':
                    if (!in_array(strtolower($v[1]), self::FORMATE_RAND, true)) {
                        throw new EroareImport('CREATE TABLE: ROW_FORMAT ' . self::scurt($v[1]) . ' nu e primit');
                    }
                    $o['format'] = strtolower($v[1]);
                    break;
                case 'auto_increment':
                case 'page_checksum':
                case 'transactional':
                case 'checksum':
                case 'pack_keys':
                case 'stats_persistent':
                case 'avg_row_length':
                case 'max_rows':
                case 'key_block_size':
                    if ($v[0] !== 'nr') {
                        throw new EroareImport('CREATE TABLE: ' . strtoupper($x) . ' cere un număr');
                    }
                    break;
                case 'comment':
                    if ($v[0] !== 'sir') {
                        throw new EroareImport('CREATE TABLE: COMMENT cere un șir');
                    }
                    break;
                default:
                    throw new EroareImport('CREATE TABLE: opțiunea tabelului ' . strtoupper(self::scurt($x)) . ' nu e primită');
            }
        }
        $this->poate('semn', ';');
        if ($this->i !== count($this->j)) {
            throw new EroareImport('CREATE TABLE: text după sfârșitul instrucțiunii');
        }
        if ($coloane === []) {
            throw new EroareImport('CREATE TABLE fără coloane');
        }
        $nume = array_column($coloane, 'nume');
        if (count(array_unique(array_map('strtolower', $nume))) !== count($nume)) {
            throw new EroareImport('CREATE TABLE: o coloană apare de două ori');
        }
        foreach ($chei as $k) {
            foreach ($k['coloane'] as [$c]) {
                if (!in_array($c, $nume, true)) {
                    throw new EroareImport('CREATE TABLE: cheia pe o coloană care nu există (' . $c . ')');
                }
            }
        }
        return ['tabel' => $tabel, 'coloane' => $coloane] + ['chei' => $chei] + $o;
    }

    /** @return array<string, mixed> */
    private function coloana(): array
    {
        $nume = self::identificator($this->cere('id'));
        $tip = $this->cere('cuv');
        if (!in_array($tip, self::TIPURI, true)) {
            throw new EroareImport('CREATE TABLE: tipul „' . self::scurt($tip) . '” al coloanei ' . $nume . ' nu e primit');
        }
        $parametri = [];
        $valori = [];
        if ($this->poate('semn', '(')) {
            if ($tip === 'enum' || $tip === 'set') {
                do {
                    $valori[] = $this->cere('sir');
                } while ($this->poate('semn', ','));
            } else {
                do {
                    $n = $this->cere('nr');
                    if (preg_match('/^[0-9]{1,5}$/', $n) !== 1) {
                        throw new EroareImport('CREATE TABLE: parametrul tipului coloanei ' . $nume . ' nu e un număr mic');
                    }
                    $parametri[] = (int) $n;
                } while ($this->poate('semn', ','));
                if (count($parametri) > 2) {
                    throw new EroareImport('CREATE TABLE: prea mulți parametri la tipul coloanei ' . $nume);
                }
            }
            $this->cere('semn', ')');
        }
        $c = ['nume' => $nume, 'tip' => $tip, 'parametri' => $parametri, 'valori' => $valori, 'unsigned' => false, 'zerofill' => false, 'charset' => null,
            'colatie' => null, 'nul' => true, 'implicit' => null, 'actualizare' => false, 'auto' => false];
        while (!$this->vede('semn', ',') && !$this->vede('semn', ')')) {
            $x = $this->cere('cuv');
            switch ($x) {
                case 'unsigned':
                    $c['unsigned'] = true;
                    break;
                case 'zerofill':
                    $c['zerofill'] = true;
                    break;
                case 'signed':
                    break;
                case 'character':
                    $this->cere('cuv', 'set');
                    $c['charset'] = self::numeSet($this->cere('cuv'));
                    break;
                case 'charset':
                    $c['charset'] = self::numeSet($this->cere('cuv'));
                    break;
                case 'collate':
                    $c['colatie'] = self::numeSet($this->cere('cuv'));
                    break;
                case 'not':
                    $this->cere('cuv', 'null');
                    $c['nul'] = false;
                    break;
                case 'null':
                    $c['nul'] = true;
                    break;
                case 'default':
                    $c['implicit'] = $this->implicit();
                    break;
                case 'on':
                    $this->cere('cuv', 'update');
                    $this->timp();
                    $c['actualizare'] = true;
                    break;
                case 'auto_increment':
                    $c['auto'] = true;
                    break;
                case 'comment':
                    $this->cere('sir');
                    break;
                case 'check':
                    // MariaDB arată o coloană JSON ca `longtext … CHECK (json_valid(`c`))`: doar exact forma aceasta, lăsată deoparte.
                    $this->cere('semn', '(');
                    $this->cere('cuv', 'json_valid');
                    $this->cere('semn', '(');
                    if ($this->cere('id') !== $nume) {
                        throw new EroareImport('CREATE TABLE: CHECK pe altă coloană');
                    }
                    $this->cere('semn', ')');
                    $this->cere('semn', ')');
                    break;
                default:
                    throw new EroareImport('CREATE TABLE: atributul „' . strtoupper(self::scurt($x)) . '” al coloanei ' . $nume . ' nu e primit');
            }
        }
        return $c;
    }

    /** CURRENT_TIMESTAMP, current_timestamp(), current_timestamp(6). */
    private function timp(): string
    {
        $x = $this->cere('cuv');
        if ($x !== 'current_timestamp') {
            throw new EroareImport('CREATE TABLE: doar CURRENT_TIMESTAMP e primit ca valoare calculată');
        }
        $f = '';
        if ($this->poate('semn', '(')) {
            if ($this->vede('nr')) {
                $f = $this->cere('nr');
                if (preg_match('/^[0-6]$/', $f) !== 1) {
                    throw new EroareImport('CREATE TABLE: precizia lui CURRENT_TIMESTAMP');
                }
            }
            $this->cere('semn', ')');
        }
        return 'CURRENT_TIMESTAMP' . ($f !== '' ? '(' . $f . ')' : '');
    }

    /** @return array{fel: string, v: ?string} */
    private function implicit(): array
    {
        if ($this->vede('sir')) {
            return ['fel' => 'sir', 'v' => $this->cere('sir')];
        }
        if ($this->vede('nr')) {
            return ['fel' => 'nr', 'v' => $this->cere('nr')];
        }
        if ($this->poate('cuv', 'null')) {
            return ['fel' => 'null', 'v' => null];
        }
        return ['fel' => 'timp', 'v' => $this->timp()];
    }

    /** @return array{fel: string, nume: ?string, coloane: list<array{0: string, 1: ?int}>} */
    private function cheie(): array
    {
        $x = $this->cere('cuv');
        $fel = match ($x) {
            'primary' => 'primary',
            'unique' => 'unique',
            'key', 'index' => 'key',
            'fulltext' => 'fulltext',
            default => throw new EroareImport('CREATE TABLE: „' . strtoupper(self::scurt($x)) . '” nu e primit (cheile străine, constrângerile și restul sunt refuzate)'),
        };
        if ($fel !== 'key') {
            if (!$this->poate('cuv', 'key')) {
                $this->poate('cuv', 'index');
            }
        }
        $nume = $fel === 'primary' ? null : ($this->vede('id') ? self::identificator($this->cere('id')) : null);
        $this->cere('semn', '(');
        $coloane = [];
        do {
            $c = self::identificator($this->cere('id'));
            $lungime = null;
            if ($this->poate('semn', '(')) {
                $n = $this->cere('nr');
                if (preg_match('/^[0-9]{1,4}$/', $n) !== 1) {
                    throw new EroareImport('CREATE TABLE: lungimea prefixului cheii');
                }
                $lungime = (int) $n;
                $this->cere('semn', ')');
            }
            $this->poate('cuv', 'asc') || $this->poate('cuv', 'desc');
            $coloane[] = [$c, $lungime];
        } while ($this->poate('semn', ','));
        $this->cere('semn', ')');
        while (!$this->vede('semn', ',') && !$this->vede('semn', ')')) {
            $x = $this->cere('cuv');
            if ($x === 'using') {
                $u = $this->cere('cuv');
                if (!in_array($u, ['btree', 'hash'], true)) {
                    throw new EroareImport('CREATE TABLE: USING ' . strtoupper(self::scurt($u)));
                }
            } elseif ($x === 'comment') {
                $this->cere('sir');
            } elseif ($x === 'key_block_size') {
                $this->poate('semn', '=');
                $this->cere('nr');
            } else {
                throw new EroareImport('CREATE TABLE: opțiunea cheii „' . strtoupper(self::scurt($x)) . '” nu e primită');
            }
        }
        return ['fel' => $fel, 'nume' => $nume, 'coloane' => $coloane];
    }

    /**
     * Instrucțiunea refăcută din forma desfăcută, cu numele tabelului dat, colațiile date prin `$colatie` (cea a serverului
     * oglinzii, când pe el lipsește) și șirurile citate de `$citeaza` (PDO::quote).
     *
     * @param array<string, mixed> $c forma din creare()
     */
    public static function ddl(array $c, string $tabel, callable $citeaza, callable $colatie): string
    {
        $q = static fn (string $n): string => '`' . str_replace('`', '``', $n) . '`';
        $linii = [];
        foreach ($c['coloane'] as $col) {
            $t = strtoupper($col['tip']);
            if ($col['valori'] !== []) {
                $t .= '(' . implode(',', array_map($citeaza, $col['valori'])) . ')';
            } elseif ($col['parametri'] !== []) {
                $t .= '(' . implode(',', $col['parametri']) . ')';
            }
            if ($col['unsigned']) {
                $t .= ' UNSIGNED';
            }
            if ($col['zerofill']) {
                $t .= ' ZEROFILL';
            }
            if ($col['charset'] !== null) {
                $t .= ' CHARACTER SET ' . $col['charset'];
            }
            if ($col['colatie'] !== null) {
                $t .= ' COLLATE ' . $colatie($col['colatie']);
            }
            $t .= $col['nul'] ? ' NULL' : ' NOT NULL';
            if ($col['implicit'] !== null) {
                $i = $col['implicit'];
                $t .= ' DEFAULT ' . match ($i['fel']) {
                    'sir' => $citeaza((string) $i['v']),
                    'nr' => (string) $i['v'],
                    'null' => 'NULL',
                    default => (string) $i['v'],
                };
            }
            if ($col['actualizare']) {
                $t .= ' ON UPDATE CURRENT_TIMESTAMP';
            }
            if ($col['auto']) {
                $t .= ' AUTO_INCREMENT';
            }
            $linii[] = '  ' . $q($col['nume']) . ' ' . $t;
        }
        foreach ($c['chei'] as $k) {
            $cols = implode(', ', array_map(static fn (array $x): string => $q($x[0]) . ($x[1] !== null ? '(' . $x[1] . ')' : ''), $k['coloane']));
            $linii[] = '  ' . match ($k['fel']) {
                'primary' => 'PRIMARY KEY',
                'unique' => 'UNIQUE KEY' . ($k['nume'] !== null ? ' ' . $q($k['nume']) : ''),
                'fulltext' => 'FULLTEXT KEY' . ($k['nume'] !== null ? ' ' . $q($k['nume']) : ''),
                default => 'KEY' . ($k['nume'] !== null ? ' ' . $q($k['nume']) : ''),
            } . ' (' . $cols . ')';
        }
        $o = ' ENGINE=' . ['innodb' => 'InnoDB', 'myisam' => 'MyISAM', 'aria' => 'Aria'][$c['motor']];
        if ($c['charset'] !== null) {
            $o .= ' DEFAULT CHARSET=' . $c['charset'];
        }
        if ($c['colatie'] !== null) {
            $o .= ' COLLATE=' . $colatie($c['colatie']);
        }
        if ($c['format'] !== null && $c['format'] !== 'default') {
            $o .= ' ROW_FORMAT=' . strtoupper($c['format']);
        }
        return 'CREATE TABLE ' . $q($tabel) . " (\n" . implode(",\n", $linii) . "\n)" . $o;
    }

    /** Antetul exact al unui rând de date: `INSERT INTO `<tabel>` (`c1`, `c2`) VALUES `. @param list<string> $coloane */
    public static function antet(string $tabel, array $coloane): string
    {
        $q = static fn (string $n): string => '`' . str_replace('`', '``', $n) . '`';
        return 'INSERT INTO ' . $q($tabel) . ' (' . implode(', ', array_map($q, $coloane)) . ') VALUES ';
    }

    /**
     * Verifică un rând de date (fără `\n`): antetul exact, apoi `(v,…,v);` cu exact `$numar` valori NULL, numere sau X'hexa'. Întoarce
     * tuplul `(…)` (textul verificat), pe care restaurarea îl pune în INSERT-ul ei; altfel aruncă.
     */
    public static function rand(string $linie, string $antet, int $numar): string
    {
        $la = strlen($antet);
        if (strncmp($linie, $antet, $la) !== 0) {
            throw new EroareImport('un rând nu începe cu INSERT INTO-ul tabelului lui (cu coloanele exportului)');
        }
        $n = strlen($linie);
        $p = $la;
        if (($linie[$p] ?? '') !== '(') {
            throw new EroareImport('un rând fără „(” după VALUES');
        }
        $p++;
        $valori = 0;
        while (true) {
            if (substr_compare($linie, 'NULL', $p, 4) === 0) {
                $p += 4;
            } elseif (($linie[$p] ?? '') === 'X' && ($linie[$p + 1] ?? '') === "'") {
                $h = strspn($linie, '0123456789ABCDEF', $p + 2);
                if ($h % 2 !== 0 || ($linie[$p + 2 + $h] ?? '') !== "'") {
                    throw new EroareImport('o valoare X\'…\' greșită');
                }
                $p += 3 + $h;
            } else {
                $l = strspn($linie, '-0123456789.eE+', $p);
                if ($l === 0 || $l > 80 || preg_match('/^-?[0-9]+(\.[0-9]+)?([eE][-+]?[0-9]+)?$/', substr($linie, $p, $l)) !== 1) {
                    throw new EroareImport('o valoare care nu e NULL, un număr sau X\'…\'');
                }
                $p += $l;
            }
            $valori++;
            $c = $linie[$p] ?? '';
            if ($c === ',') {
                $p++;
                continue;
            }
            if ($c === ')') {
                $p++;
                break;
            }
            throw new EroareImport('un rând cu un semn nepermis între valori');
        }
        if ($p !== $n - 1 || $linie[$p] !== ';') {
            throw new EroareImport('un rând cu text după tuplul lui (doar „);” la sfârșit)');
        }
        if ($valori !== $numar) {
            throw new EroareImport('un rând cu ' . $valori . ' valori, nu ' . $numar);
        }
        return substr($linie, $la, $n - 1 - $la);
    }

    /** Forma unei valori în export (ca exportatorul): NULL, numărul (coloanele numerice), altfel X'HEXA'. */
    public static function valoare(mixed $v, bool $numeric): string
    {
        if ($v === null) {
            return 'NULL';
        }
        $v = (string) $v;
        if ($numeric && preg_match('/^-?[0-9]+(\.[0-9]+)?([eE][-+]?[0-9]+)?$/', $v) === 1) {
            return $v;
        }
        return "X'" . strtoupper(bin2hex($v)) . "'";
    }
}
