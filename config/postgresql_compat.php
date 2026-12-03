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

    public function translate(string $sql): string
    {
        $sql = str_replace('`', '"', $sql);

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

        $sql = preg_replace_callback('/\bIF\s*\(([^,]+),([^,]+),([^\)]+)\)/i',
            fn($m) => 'CASE WHEN ' . trim($m[1]) . ' THEN ' . trim($m[2]) . ' ELSE ' . trim($m[3]) . ' END', $sql);

        $sql = preg_replace_callback('/\bTIMESTAMPDIFF\s*\(\s*(SECOND|MINUTE|HOUR|DAY|WEEK|MONTH|YEAR)\s*,\s*([^,]+),\s*([^\)]+)\)/i', function ($m) {
            $unit = strtoupper($m[1]);
            if ($unit === 'SECOND') return "EXTRACT(EPOCH FROM (" . trim($m[3]) . '-' . trim($m[2]) . "))";
            if ($unit === 'MINUTE') return "FLOOR(EXTRACT(EPOCH FROM (" . trim($m[3]) . '-' . trim($m[2]) . "))/60)";
            if ($unit === 'HOUR') return "FLOOR(EXTRACT(EPOCH FROM (" . trim($m[3]) . '-' . trim($m[2]) . "))/3600)";
            if ($unit === 'DAY') return "FLOOR(EXTRACT(EPOCH FROM (" . trim($m[3]) . '-' . trim($m[2]) . "))/86400)";
            if ($unit === 'WEEK') return "FLOOR(EXTRACT(EPOCH FROM (" . trim($m[3]) . '-' . trim($m[2]) . "))/604800)";
            if ($unit === 'MONTH') return "FLOOR(EXTRACT(YEAR FROM age(" . trim($m[3]) . ',' . trim($m[2]) . "))*12+EXTRACT(MONTH FROM age(" . trim($m[3]) . ',' . trim($m[2]) . ")))";
            return "FLOOR(EXTRACT(YEAR FROM age(" . trim($m[3]) . ',' . trim($m[2]) . "))";
        }, $sql);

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
        $sql = preg_replace('/\s+COLLATE\s+[A-Za-z0-9_]+/i', '', $sql);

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

        return trim($sql);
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
        $sql = preg_replace_callback('/,\s*UNIQUE\s+(?:KEY|INDEX)\s+"?\w+"?\s*' . $cols . '/i',
            fn($m) => ', UNIQUE (' . preg_replace('/\s*\(\d+\)/', '', $m[1]) . ')', $sql);
        $sql = preg_replace('/,\s*(?:FULLTEXT\s+|SPATIAL\s+)?(?:KEY|INDEX)\s+"?\w+"?\s*' . $cols . '/i', '', $sql);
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
        while (preg_match('/\bSUM\s*\(/i', $sql, $m, PREG_OFFSET_CAPTURE, $pos)) {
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
            $out .= substr($sql, $pos, $start - $pos) . 'SUM(' . $inner . ')';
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
        return (bool)preg_match('/(<>|!=|<=|>=|=|<|>)|\b(AND|OR|NOT|IN|IS|LIKE|BETWEEN)\b/i', $flat);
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
