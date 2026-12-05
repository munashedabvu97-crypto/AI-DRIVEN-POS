<?php

class PostgreSQLPDO extends PDO
{
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $translated = $this->translate($query);
        $this->lastTranslatedQuery = $translated;
        return parent::prepare($translated, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $translated = $this->translate($query);
        $this->lastTranslatedQuery = $translated;
        if ($fetchMode === null) {
            return parent::query($translated);
        }
        return parent::query($translated, $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        $translated = $this->translate($statement);
        $this->lastTranslatedQuery = $translated;
        return parent::exec($translated);
    }

    private string $lastTranslatedQuery = '';

    /** @var array<string,string> Translations already worked out in this request. */
    private static array $translated = [];

    public function translate(string $sql): string
    {
        if (isset(self::$translated[$sql])) {
            return self::$translated[$sql];
        }
        if (count(self::$translated) > 500) {
            self::$translated = [];
        }
        return self::$translated[$sql] = $this->translateSql($sql);
    }

    private function translateSql(string $sql): string
    {
        $sql = str_replace('`', '"', $sql);

        // MySQL: SET time_zone = '+02:00'  ->  PostgreSQL: SET TIME ZONE INTERVAL '+02:00' HOUR TO MINUTE
        if (preg_match('/^\s*SET\s+(?:SESSION\s+)?time_zone\s*=\s*\'([+-]\d{1,2}:\d{2})\'\s*;?\s*$/i', $sql, $m)) {
            return "SET TIME ZONE INTERVAL '" . $m[1] . "' HOUR TO MINUTE";
        }
        if (preg_match('/^\s*SET\s+(?:SESSION\s+)?time_zone\s*=\s*(\'[^\']+\')\s*;?\s*$/i', $sql, $m)) {
            return 'SET TIME ZONE ' . $m[1];
        }

        $sql = preg_replace('/\bNOW\s*\(\s*\)/i', 'CURRENT_TIMESTAMP', $sql);
        $sql = preg_replace('/\bCURDATE\s*\(\s*\)/i', 'CURRENT_DATE', $sql);
        $sql = preg_replace('/\bIFNULL\s*\(/i', 'COALESCE(', $sql);

        $sql = preg_replace_callback('/\bDATE_SUB\s*\((.*?),\s*INTERVAL\s+(\d+)\s+(SECOND|MINUTE|HOUR|DAY|WEEK|MONTH|YEAR)\)/is',
            fn($m) => trim($m[1]) . " - INTERVAL '" . $m[2] . ' ' . strtoupper($m[3]) . "'", $sql);
        $sql = preg_replace_callback('/\bDATE_ADD\s*\((.*?),\s*INTERVAL\s+(\d+)\s+(SECOND|MINUTE|HOUR|DAY|WEEK|MONTH|YEAR)\)/is',
            fn($m) => trim($m[1]) . " + INTERVAL '" . $m[2] . ' ' . strtoupper($m[3]) . "'", $sql);
        $sql = preg_replace('/\bDATE_SUB\s*\(\s*(?:NOW\s*\(\s*\)|CURRENT_TIMESTAMP)\s*,\s*INTERVAL\s*\?\s+SECOND\s*\)/i', 'CURRENT_TIMESTAMP - (CAST(? AS INTEGER) * INTERVAL \'1 second\')', $sql);
        $sql = preg_replace('/\bDATE_ADD\s*\(\s*(?:NOW\s*\(\s*\)|CURRENT_TIMESTAMP)\s*,\s*INTERVAL\s*\?\s+SECOND\s*\)/i', 'CURRENT_TIMESTAMP + (CAST(? AS INTEGER) * INTERVAL \'1 second\')', $sql);

        $sql = preg_replace_callback('/\bDATE_FORMAT\s*\(([^,]+),\s*[\'\"]([^\'\"]*)[\'\"]\)/i', function ($m) {
            $map = [
                '%Y' => 'YYYY', '%m' => 'MM', '%d' => 'DD', '%H' => 'HH24', '%h' => 'HH12',
                '%i' => 'MI', '%s' => 'SS', '%M' => 'Month', '%p' => 'AM',
            ];
            $format = strtr($m[2], $map);
            return "TO_CHAR(" . trim($m[1]) . ", '" . $format . "')";
        }, $sql);

        $sql = preg_replace('/\bDATE\s*\(([^()]*(?:\([^()]*\)[^()]*)*)\)/i', 'CAST($1 AS DATE)', $sql);
        $sql = preg_replace('/\bCONCAT\s*\(/i', 'CONCAT(', $sql);

        // MySQL functions whose arguments may contain commas or nested calls: parsed properly.
        $sql = $this->replaceFunction($sql, 'IF', function (array $a) {
            return count($a) === 3 ? "CASE WHEN {$a[0]} THEN {$a[1]} ELSE {$a[2]} END" : null;
        });
        $sql = $this->replaceFunction($sql, 'TIMESTAMPDIFF', function (array $a) {
            if (count($a) !== 3) return null;
            $unit = strtoupper($a[0]);
            $secs = "EXTRACT(EPOCH FROM (({$a[2]}) - ({$a[1]})))";
            $age = "age({$a[2]}, {$a[1]})";
            switch ($unit) {
                case 'SECOND': return "FLOOR($secs)";
                case 'MINUTE': return "FLOOR($secs / 60)";
                case 'HOUR':   return "FLOOR($secs / 3600)";
                case 'DAY':    return "FLOOR($secs / 86400)";
                case 'WEEK':   return "FLOOR($secs / 604800)";
                case 'MONTH':  return "(EXTRACT(YEAR FROM $age) * 12 + EXTRACT(MONTH FROM $age))";
                case 'YEAR':   return "EXTRACT(YEAR FROM $age)";
            }
            return null;
        });
        $sql = $this->replaceFunction($sql, 'DATEDIFF', function (array $a) {
            return count($a) === 2 ? "(CAST({$a[0]} AS DATE) - CAST({$a[1]} AS DATE))" : null;
        });
        $sql = $this->replaceFunction($sql, 'SUBSTRING_INDEX', function (array $a) {
            if (count($a) !== 3) return null;
            if (trim($a[2]) === '1') return "split_part({$a[0]}, {$a[1]}, 1)";
            if (trim($a[2]) === '-1') return "reverse(split_part(reverse({$a[0]}), reverse({$a[1]}), 1))";
            return null;
        });
        $sql = preg_replace('/\bAS\s+(?:UNSIGNED|SIGNED)(?:\s+INTEGER)?\b/i', 'AS BIGINT', $sql);

        if (preg_match('/^\s*SHOW\s+TABLES\s+LIKE\s+[\'\"]([^\'\"]+)/i', $sql, $m)) {
            return "SELECT table_name AS \"Tables_in_database\" FROM information_schema.tables WHERE table_schema = 'public' AND table_name LIKE '" . str_replace("'", "''", $m[1]) . "'";
        }
        if (preg_match('/^\s*SHOW\s+COLUMNS\s+FROM\s+(\S+)(?:\s+LIKE\s+[\'\"]([^\'\"]+)[\'\"])?/i', $sql, $m)) {
            $table = trim(str_replace('"', '', $m[1]), " ;");
            $where = "";
            if (isset($m[2])) {
                $where = " AND column_name = '" . str_replace("'", "''", $m[2]) . "'";
            }
            return "SELECT column_name AS \"Field\", data_type AS \"Type\", is_nullable AS \"Null\", NULL AS \"Key\", column_default AS \"Default\", '' AS \"Extra\" FROM information_schema.columns WHERE table_schema = 'public' AND table_name = '" . str_replace("'", "''", $table) . "'" . $where . " ORDER BY ordinal_position";
        }

        $insertIgnore = (bool)preg_match('/\\bINSERT\\s+IGNORE\\s+INTO\\b/i', $sql);
        $sql = preg_replace('/\\bINSERT\\s+IGNORE\\s+INTO\\b/i', 'INSERT INTO', $sql);
        if ($insertIgnore) {
            $sql = rtrim($sql, " ;") . ' ON CONFLICT DO NOTHING';
        }

        $sql = preg_replace('/\s+ON\s+DUPLICATE\s+KEY\s+UPDATE\b.*$/is', '', $sql);

        $sql = preg_replace('/\bLIMIT\s+([0-9]+)\s*,\s*([0-9]+)\b/', 'LIMIT $2 OFFSET $1', $sql);

        // Leave ? placeholders alone: PDO binds them itself on PostgreSQL. Rewriting them to
        // $1, $2 … hides them from PDO, so the values are never sent and arrive as NULL.

        $sql = str_ireplace('DATABASE()', 'current_schema()', $sql);
        $sql = preg_replace('/\bCONVERT\s*\(([^,]+?)\s+USING\s+utf8mb4\)/i', '$1', $sql);
        // CONVERT(<expression with commas> USING charset): PostgreSQL text is already UTF-8
        $sql = $this->replaceFunction($sql, 'CONVERT', function (array $a) {
            return (count($a) === 1 && preg_match('/^(.*)\s+USING\s+\w+$/is', trim($a[0]), $m)) ? '(' . $m[1] . ')' : null;
        });
        // MySQL's REGEXP_REPLACE replaces every match; PostgreSQL's only the first unless given 'g'
        $sql = $this->replaceFunction($sql, 'REGEXP_REPLACE', function (array $a) {
            return count($a) === 3 ? "REGEXP_REPLACE({$a[0]}, {$a[1]}, {$a[2]}, 'g')" : null;
        });
        // MySQL "INTERVAL 7 DAY" -> PostgreSQL "INTERVAL '7 DAY'"
        // (outside quoted text only, so stored values are never changed)
        $parts = preg_split("/('(?:[^']|'')*')/", $sql, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                $part = preg_replace('/\bINTERVAL\s+(\d+)\s+(SECOND|MINUTE|HOUR|DAY|WEEK|MONTH|YEAR)S?\b/i', "INTERVAL '$1 $2'", $part);
                // MySQL "x REGEXP 'p'" / "x NOT REGEXP 'p'" -> PostgreSQL "x ~ 'p'" / "x !~ 'p'"
                $part = preg_replace('/\bNOT\s+(?:REGEXP|RLIKE)\b/i', '!~', $part);
                $parts[$i] = preg_replace('/\b(?:REGEXP|RLIKE)\b(?!_)/i', '~', $part);
            }
        }
        $sql = implode('', $parts);
        $sql = preg_replace('/\s+COLLATE\s+[A-Za-z0-9_]+/i', '', $sql);

        if (preg_match('/^\s*ALTER\s+TABLE\b/i', $sql)) {
            $sql = preg_replace('/\s+(?:AFTER\s+"?\w+"?|FIRST)(?=\s*(?:,|;|$))/i', '', $sql);
        }
        if (preg_match('/^\s*CREATE\s+TABLE\b/i', $sql)) {
            $sql = $this->translateCreateTable($sql);
        }

        $sql = preg_replace('/\bINT\s+AUTO_INCREMENT\b/i', 'BIGSERIAL', $sql);
        $sql = preg_replace('/\bTINYINT\s*\(\s*1\s*\)/i', 'SMALLINT', $sql);
        $sql = preg_replace('/\bTINYINT\b/i', 'SMALLINT', $sql);
        $sql = preg_replace('/\bDATETIME\b/i', 'TIMESTAMP', $sql);
        $sql = preg_replace('/\bENUM\s*\([^)]*\)/i', 'TEXT', $sql);
        $sql = preg_replace('/\s+DEFAULT\s+CURRENT_TIMESTAMP\s+ON\s+UPDATE\s+CURRENT_TIMESTAMP/i', ' DEFAULT CURRENT_TIMESTAMP', $sql);
        $sql = preg_replace('/\s+(ENGINE|CHARSET|COLLATE)\s*=?[^;]*$/i', '', $sql);

        $sql = $this->rewriteBooleanSums($sql);
        $sql = $this->caseInsensitiveLike($sql);

        return trim($sql);
    }

    /**
     * MySQL/MariaDB's LIKE ignores case (utf8mb4_general_ci); PostgreSQL's does not, so product,
     * customer and conversation searches would stop matching "milk" against "Milk". Rewrite LIKE
     * to ILIKE outside quoted string literals only, so stored text is never altered.
     */
    private function caseInsensitiveLike(string $sql): string
    {
        $parts = preg_split("/('(?:[^']|'')*')/", $sql, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                $parts[$i] = preg_replace('/(?<![\w"])LIKE\b/i', 'ILIKE', $part);
            }
        }
        return implode('', $parts);
    }

    /**
     * Rewrite every call NAME(arg, arg, ...) using $build(array $args) — arguments are split on
     * top-level commas only (nested calls and string literals are respected) and are themselves
     * rewritten first. When $build returns null the call is left as it was.
     */
    private function replaceFunction(string $sql, string $name, callable $build): string
    {
        $out = '';
        $pos = 0;
        $len = strlen($sql);
        while (preg_match('/(?<![\w.])' . preg_quote($name, '/') . '\s*\(/i', $sql, $m, PREG_OFFSET_CAPTURE, $pos)) {
            $start = $m[0][1];
            $i = $start + strlen($m[0][0]);
            $depth = 1;
            $args = [];
            $argStart = $i;
            $inStr = false;
            for (; $i < $len; $i++) {
                $c = $sql[$i];
                if ($inStr) {
                    if ($c === "'") {
                        if ($i + 1 < $len && $sql[$i + 1] === "'") { $i++; } else { $inStr = false; }
                    }
                    continue;
                }
                if ($c === "'") { $inStr = true; }
                elseif ($c === '(') { $depth++; }
                elseif ($c === ')') {
                    if (--$depth === 0) { break; }
                } elseif ($c === ',' && $depth === 1) {
                    $args[] = substr($sql, $argStart, $i - $argStart);
                    $argStart = $i + 1;
                }
            }
            if ($depth !== 0) {
                break; // unbalanced: leave the rest untouched
            }
            $args[] = substr($sql, $argStart, $i - $argStart);
            $args = array_map(fn($a) => trim($this->replaceFunction($a, $name, $build)), $args);
            $replacement = $build($args);
            $out .= substr($sql, $pos, $start - $pos)
                . ($replacement ?? substr($sql, $start, $i + 1 - $start));
            $pos = $i + 1;
        }
        return $out . substr($sql, $pos);
    }

    /**
     * MySQL-only parts of CREATE TABLE that PostgreSQL rejects (which made the whole statement
     * fail, so the table was never created):
     *   INDEX/KEY name (cols)        -> dropped (an index is an optimisation, not a constraint)
     *   UNIQUE KEY/INDEX name (cols) -> UNIQUE (cols)
     *   INT(11), UNSIGNED, AUTO_INCREMENT variants -> PostgreSQL types
     */
    private function translateCreateTable(string $sql): string
    {
        // column lists may hold MySQL prefix lengths such as name(191); PostgreSQL has none
        $cols = '\(((?:[^()]|\(\d+\))*)\)';
        $sql = preg_replace_callback('/,\s*UNIQUE\s+(?:KEY|INDEX)\s*(?:"?\w+"?\s*)?' . $cols . '/i',
            fn($m) => ', UNIQUE (' . preg_replace('/\s*\(\d+\)/', '', $m[1]) . ')', $sql);
        $sql = preg_replace('/,\s*(?:FULLTEXT\s+|SPATIAL\s+)?(?:KEY|INDEX)\s*(?:"?\w+"?\s*)?' . $cols . '/i', '', $sql);
        $sql = preg_replace('/\b(BIGINT|INT|INTEGER|SMALLINT|MEDIUMINT)\s*\(\s*\d+\s*\)/i', '$1', $sql);
        $sql = preg_replace('/\bMEDIUMINT\b/i', 'INTEGER', $sql);
        $sql = preg_replace('/\s+UNSIGNED\b/i', '', $sql);
        $sql = preg_replace('/\b(?:INT|INTEGER)\s+NOT\s+NULL\s+AUTO_INCREMENT\b/i', 'BIGSERIAL', $sql);
        $sql = preg_replace('/\bBIGINT\s+(?:NOT\s+NULL\s+)?AUTO_INCREMENT\b/i', 'BIGSERIAL', $sql);
        $sql = preg_replace('/\bINTEGER\s+AUTO_INCREMENT\b/i', 'BIGSERIAL', $sql);
        $sql = preg_replace('/\b(MEDIUMTEXT|LONGTEXT|TINYTEXT)\b/i', 'TEXT', $sql);
        $sql = preg_replace('/\bDOUBLE\b(?!\s+PRECISION)/i', 'DOUBLE PRECISION', $sql);
        $sql = preg_replace('/\s+COMMENT\s+\'(?:[^\']|\'\')*\'/i', '', $sql);
        return $sql;
    }

    /**
     * MySQL lets SUM() count rows with a boolean, e.g. SUM(qty > 0 AND active = 1); PostgreSQL
     * does not. Wrap only those SUMs in CASE WHEN … THEN 1 ELSE 0 END. Parentheses are matched
     * properly and SUMs that are already CASE expressions or plain arithmetic are left untouched.
     */
    private function rewriteBooleanSums(string $sql): string
    {
        $out = '';
        $pos = 0;
        $len = strlen($sql);
        while (preg_match('/\b(SUM|MAX|MIN)\s*\(/i', $sql, $m, PREG_OFFSET_CAPTURE, $pos)) {
            $start = $m[0][1];
            $open = $start + strlen($m[0][0]); // first char inside the parenthesis
            // find the matching closing parenthesis, skipping string literals
            $depth = 1;
            $i = $open;
            $inStr = false;
            for (; $i < $len; $i++) {
                $c = $sql[$i];
                if ($inStr) {
                    if ($c === "'") {
                        if ($i + 1 < $len && $sql[$i + 1] === "'") { $i++; } else { $inStr = false; }
                    }
                    continue;
                }
                if ($c === "'") { $inStr = true; continue; }
                if ($c === '(') { $depth++; }
                elseif ($c === ')') { if (--$depth === 0) { break; } }
            }
            if ($depth !== 0) {
                break; // unbalanced: leave the rest as is
            }
            $inner = substr($sql, $open, $i - $open);
            $inner = $this->rewriteBooleanSums($inner); // nested SUMs
            if ($this->isBooleanExpression($inner)) {
                $inner = 'CASE WHEN ' . trim($inner) . ' THEN 1 ELSE 0 END';
            }
            $out .= substr($sql, $pos, $start - $pos) . strtoupper($m[1][0]) . '(' . $inner . ')';
            $pos = $i + 1;
        }
        return $out . substr($sql, $pos);
    }

    /** True when an expression has a comparison or AND/OR/NOT/IN/IS/LIKE at its top level. */
    private function isBooleanExpression(string $expr): bool
    {
        $expr = trim($expr);
        if ($expr === '' || preg_match('/^(CASE|DISTINCT)\b/i', $expr)) {
            return false;
        }
        // blank out string literals and anything inside parentheses, keep only the top level
        $flat = preg_replace("/'(?:[^']|'')*'/", "''", $expr);
        do {
            $flat = preg_replace('/\([^()]*\)/', ' ', $flat, -1, $n);
        } while ($n > 0);
        return (bool)preg_match('/(<>|!=|<=|>=|=|<|>)|\b(AND|OR|NOT|IN|IS|I?LIKE|BETWEEN)\b/i', $flat);
    }

    public function lastInsertId(?string $name = null): string|false
    {
        if ($name) {
            try { return parent::lastInsertId($name); } catch (Throwable $e) {}
        }
        if (preg_match('/\\bINSERT\\s+INTO\\s+["`]?(\\w+)/i', $this->lastTranslatedQuery, $m)) {
            $table = $m[1];
            try {
                $stmt = parent::query("SELECT currval('" . str_replace("'", "''", $table . '_id_seq') . "')");
                $value = $stmt ? $stmt->fetchColumn() : false;
                return $value === false ? false : (string)$value;
            } catch (Throwable $e) {
                return false;
            }
        }
        return false;
    }
}

/**
 * Columns in other tables that have a foreign key to $table.$column, as [[table, column], ...].
 * Works on MySQL/MariaDB and PostgreSQL (their catalogues differ).
 */
function dbForeignKeysTo(PDO $db, string $table, string $column): array
{
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
        $stmt = $db->prepare(
            "SELECT kcu.table_name AS t, kcu.column_name AS c
             FROM information_schema.table_constraints tc
             JOIN information_schema.key_column_usage kcu
               ON kcu.constraint_name = tc.constraint_name AND kcu.constraint_schema = tc.constraint_schema
             JOIN information_schema.constraint_column_usage ccu
               ON ccu.constraint_name = tc.constraint_name AND ccu.constraint_schema = tc.constraint_schema
             WHERE tc.constraint_type = 'FOREIGN KEY' AND tc.table_schema = current_schema()
               AND ccu.table_name = ? AND ccu.column_name = ?"
        );
    } else {
        $stmt = $db->prepare(
            'SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = ? AND REFERENCED_COLUMN_NAME = ?'
        );
    }
    $stmt->execute([$table, $column]);
    return array_map(static fn($r) => [$r['t'], $r['c']], $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Columns in other tables that point at $table.$column through a foreign key, on MySQL/MariaDB and
 * PostgreSQL alike: [['tbl' => ..., 'col' => ..., 'coltype' => ..., 'nullable' => 'YES'|'NO'], ...]
 */
function dbReferencingColumns(PDO $db, string $table, string $column = 'id'): array
{
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
        $stmt = $db->prepare(
            "SELECT DISTINCT kcu.table_name AS tbl, kcu.column_name AS col, c.data_type AS coltype, c.is_nullable AS nullable
             FROM information_schema.table_constraints tc
             JOIN information_schema.key_column_usage kcu
               ON kcu.constraint_name = tc.constraint_name AND kcu.constraint_schema = tc.constraint_schema
             JOIN information_schema.constraint_column_usage ccu
               ON ccu.constraint_name = tc.constraint_name AND ccu.constraint_schema = tc.constraint_schema
             JOIN information_schema.columns c
               ON c.table_schema = kcu.table_schema AND c.table_name = kcu.table_name AND c.column_name = kcu.column_name
             WHERE tc.constraint_type = 'FOREIGN KEY' AND tc.table_schema = current_schema()
               AND ccu.table_name = ? AND ccu.column_name = ?"
        );
    } else {
        $stmt = $db->prepare(
            "SELECT k.TABLE_NAME AS tbl, k.COLUMN_NAME AS col, c.COLUMN_TYPE AS coltype, c.IS_NULLABLE AS nullable
             FROM information_schema.KEY_COLUMN_USAGE k
             JOIN information_schema.COLUMNS c
               ON c.TABLE_SCHEMA = k.TABLE_SCHEMA AND c.TABLE_NAME = k.TABLE_NAME AND c.COLUMN_NAME = k.COLUMN_NAME
             WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = ? AND k.REFERENCED_COLUMN_NAME = ?"
        );
    }
    $stmt->execute([$table, $column]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Lets $table.$column hold NULL (MySQL needs the column's full type, PostgreSQL does not). */
function dbAllowNull(PDO $db, string $table, string $column, string $mysqlType = ''): void
{
    if (!preg_match('/^[A-Za-z0-9_]+$/', $table . $column)) {
        throw new InvalidArgumentException('Unexpected table or column name.');
    }
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
        $db->exec("ALTER TABLE \"$table\" ALTER COLUMN \"$column\" DROP NOT NULL");
    } else {
        $db->exec("ALTER TABLE `$table` MODIFY `$column` $mysqlType NULL");
    }
}
