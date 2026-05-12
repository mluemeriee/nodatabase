<?php

class JsonPDO extends PDO
{
    private string $dir;
    private array $data = [];
    private int|string|null $lastId = null;
    private bool $inTransaction = false;
    private array $transactionData = [];

    private array $tables = [
        'admin_accounts', 'authorized_people', 'calendar_events', 'classes',
        'class_members', 'comments', 'notifications', 'posts', 'post_files',
        'subjects', 'subject_members', 'submissions', 'submission_files',
        'system_settings', 'users',
    ];

    private array $autoIncrement = [
        'admin_accounts' => 'id',
        'calendar_events' => 'id',
        'post_files' => 'id',
        'submissions' => 'id',
        'submission_files' => 'id',
        'users' => 'id',
    ];

    public function __construct(?string $dir = null)
    {
        $this->dir = $dir ?: __DIR__ . DIRECTORY_SEPARATOR . 'data';
        if (!is_dir($this->dir)) {
            mkdir($this->dir, 0775, true);
        }
        $this->initializeStorage();
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new JsonPDOStatement($this, $query);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $stmt = new JsonPDOStatement($this, $query);
        $stmt->execute();
        return $stmt;
    }

    public function quote(string $string, int $type = PDO::PARAM_STR): string|false
    {
        return "'" . str_replace("'", "''", $string) . "'";
    }

    public function lastInsertId(?string $name = null): string|false
    {
        return $this->lastId === null ? '0' : (string) $this->lastId;
    }

    public function beginTransaction(): bool
    {
        $this->transactionData = $this->loadAll();
        $this->inTransaction = true;
        return true;
    }

    public function commit(): bool
    {
        if ($this->inTransaction) {
            $this->saveAll($this->transactionData);
        }
        $this->inTransaction = false;
        $this->transactionData = [];
        return true;
    }

    public function rollBack(): bool
    {
        $this->inTransaction = false;
        $this->transactionData = [];
        return true;
    }

    public function run(string $sql, array $params = []): array
    {
        $sql = trim(preg_replace('/\s+/', ' ', $sql));
        $verb = strtoupper(strtok($sql, ' '));

        return match ($verb) {
            'SELECT' => ['rows' => $this->select($sql, $params), 'affected' => 0],
            'INSERT' => $this->insert($sql, $params),
            'UPDATE' => $this->update($sql, $params),
            'DELETE' => $this->delete($sql, $params),
            default => ['rows' => [], 'affected' => 0],
        };
    }

    private function initializeStorage(): void
    {
        $hasAnyTable = false;
        foreach ($this->tables as $table) {
            if (is_file($this->path($table))) {
                $hasAnyTable = true;
                break;
            }
        }

        if (!$hasAnyTable && is_file(__DIR__ . '/helios_db.sql')) {
            $this->importSqlDump(__DIR__ . '/helios_db.sql');
        }

        foreach ($this->tables as $table) {
            if (!is_file($this->path($table))) {
                $this->writeTable($table, []);
            }
        }
    }

    private function importSqlDump(string $file): void
    {
        $contents = file_get_contents($file);
        $data = array_fill_keys($this->tables, []);

        if (preg_match_all('/INSERT INTO `([^`]+)` \((.*?)\) VALUES\s*(.*?);/s', $contents, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $table = $match[1];
                if (!isset($data[$table])) {
                    continue;
                }
                $columns = array_map(fn($c) => trim($c, " `"), explode(',', $match[2]));
                foreach ($this->parseSqlRows($match[3]) as $values) {
                    $row = [];
                    foreach ($columns as $i => $column) {
                        $row[$column] = $values[$i] ?? null;
                    }
                    $data[$table][] = $row;
                }
            }
        }

        foreach ($data as $table => $rows) {
            $this->writeTable($table, $rows);
        }
    }

    private function parseSqlRows(string $valuesSql): array
    {
        $rows = [];
        $len = strlen($valuesSql);
        $row = [];
        $value = '';
        $inString = false;
        $escape = false;
        $inRow = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $valuesSql[$i];
            if ($inString) {
                if ($escape) {
                    $value .= $ch;
                    $escape = false;
                } elseif ($ch === '\\') {
                    $escape = true;
                } elseif ($ch === "'") {
                    if (($valuesSql[$i + 1] ?? '') === "'") {
                        $value .= "'";
                        $i++;
                    } else {
                        $inString = false;
                    }
                } else {
                    $value .= $ch;
                }
                continue;
            }

            if ($ch === "'") {
                $inString = true;
            } elseif ($ch === '(') {
                $inRow = true;
                $row = [];
                $value = '';
            } elseif ($ch === ',' && $inRow) {
                $row[] = $this->sqlLiteral($value);
                $value = '';
            } elseif ($ch === ')' && $inRow) {
                $row[] = $this->sqlLiteral($value);
                $rows[] = $row;
                $inRow = false;
                $value = '';
            } elseif ($inRow) {
                $value .= $ch;
            }
        }

        return $rows;
    }

    private function sqlLiteral(string $value): mixed
    {
        $value = trim($value);
        if (strcasecmp($value, 'NULL') === 0) {
            return null;
        }
        if (is_numeric($value)) {
            return str_contains($value, '.') ? (float) $value : (int) $value;
        }
        return $value;
    }

    private function select(string $sql, array $params): array
    {
        $lower = strtolower($sql);
        $data = $this->data();

        if (str_contains($lower, 'from classes c') && str_contains($lower, 'class_members cm') && str_contains($lower, 'count(cm.username)')) {
            return $this->classesWithStudentCounts($data);
        }
        if (str_contains($lower, 'from class_members') && str_contains($lower, 'group by class_id')) {
            return $this->groupCount($data['class_members'], 'class_id', 'cnt');
        }
        if (str_contains($lower, 'from class_members sm') && str_contains($lower, 'join subjects s')) {
            $subjectId = $params[0] ?? null;
            $classId = $params[1] ?? null;
            $username = $params[2] ?? null;
            $subjectIds = array_column(array_filter($data['subjects'], fn($s) => (string)($s['class_id'] ?? '') === (string)$classId && (string)($s['id'] ?? '') !== (string)$subjectId), 'id');
            $count = count(array_filter($data['subject_members'], fn($m) => in_array($m['subject_id'] ?? null, $subjectIds, true) && (string)($m['username'] ?? '') === (string)$username));
            return [['COUNT(*)' => $count, 'count' => $count]];
        }
        if (str_contains($lower, 'from classes c') && str_contains($lower, 'join class_members')) {
            $username = $params[0] ?? null;
            $classIds = array_column(array_filter($data['class_members'], fn($m) => (string)($m['username'] ?? '') === (string)$username), 'class_id');
            return $this->sortRows(array_values(array_filter($data['classes'], fn($c) => in_array($c['id'] ?? null, $classIds, true))), $sql);
        }
        if (str_contains($lower, 'from classes c') && str_contains($lower, 'left join subjects')) {
            $u1 = $params[0] ?? null;
            $u2 = $params[1] ?? $u1;
            $classIds = array_column(array_filter($data['subjects'], fn($s) => (string)($s['faculty'] ?? '') === (string)$u2), 'class_id');
            $rows = array_filter($data['classes'], fn($c) => (string)($c['owner'] ?? '') === (string)$u1 || in_array($c['id'] ?? null, $classIds, true));
            return $this->sortRows(array_values($rows), $sql);
        }
        if (str_contains($lower, 'from calendar_events e')) {
            return $this->calendarEvents($sql, $params, $data);
        }
        if (str_contains($lower, 'from calendar_events') && str_contains($lower, 'year(event_date)')) {
            $year = (string)($params[0] ?? date('Y'));
            $events = array_filter($data['calendar_events'], fn($e) => str_starts_with((string)($e['event_date'] ?? ''), $year . '-'));
            $groups = [];
            foreach ($events as $event) {
                $groups[$event['event_date']] = ($groups[$event['event_date']] ?? 0) + 1;
            }
            return array_map(fn($date, $count) => ['event_date' => $date, 'cnt' => $count], array_keys($groups), $groups);
        }
        if (str_contains($lower, 'from subjects s') && str_contains($lower, 'join classes c')) {
            $rows = $data['subjects'];
            if (str_contains($lower, 's.faculty = ?')) {
                $faculty = $params[0] ?? null;
                $rows = array_values(array_filter($rows, fn($s) => (string)($s['faculty'] ?? '') === (string)$faculty));
            }
            foreach ($rows as &$row) {
                $class = $this->findOne($data['classes'], 'id', $row['class_id'] ?? null);
                $row['class_name'] = $class['name'] ?? null;
            }
            unset($row);
            return $this->sortRows($this->project($rows, preg_replace('/^SELECT\s+(.+?)\s+FROM\s+.*$/i', '$1', $sql)), $sql);
        }

        if (!preg_match('/^SELECT (.+?) FROM ([a-z_]+)(?:\s+\w+)?(?: WHERE (.*?))?(?: GROUP BY .*?)?(?: ORDER BY .*?)?(?: LIMIT (\d+))?$/i', $sql, $m)) {
            return [];
        }

        $columns = trim($m[1]);
        $table = $m[2];
        $where = $m[3] ?? '';
        $limit = isset($m[4]) ? (int) $m[4] : null;
        $rows = $data[$table] ?? [];
        if ($where !== '') {
            $rows = array_values(array_filter($rows, fn($row) => $this->matchesWhere($row, $where, $params)));
        }
        $rows = $this->sortRows($rows, $sql);

        if (preg_match('/COUNT\(\*\)|COUNT\([^)]+\)/i', $columns)) {
            return [['COUNT(*)' => count($rows), 'count' => count($rows), 'cnt' => count($rows)]];
        }
        if ($limit !== null) {
            $rows = array_slice($rows, 0, $limit);
        }

        return $this->project($rows, $columns);
    }

    private function insert(string $sql, array $params): array
    {
        if (!preg_match('/INSERT(?: IGNORE)? INTO ([a-z_]+) \((.*?)\) VALUES \((.*?)\)/i', $sql, $m)) {
            return ['rows' => [], 'affected' => 0];
        }
        $table = $m[1];
        $columns = array_map(fn($c) => trim($c, " `"), explode(',', $m[2]));
        $tokens = array_map('trim', explode(',', $m[3]));
        $data = $this->data();
        $row = [];
        $paramIndex = 0;

        foreach ($columns as $i => $column) {
            $token = $tokens[$i] ?? '?';
            $row[$column] = $this->valueForToken($token, $params, $paramIndex);
        }

        if (isset($this->autoIncrement[$table]) && !isset($row[$this->autoIncrement[$table]])) {
            $key = $this->autoIncrement[$table];
            $row[$key] = $this->nextNumericId($data[$table], $key);
        }

        foreach ($this->defaultColumns($table) as $column => $value) {
            if (!array_key_exists($column, $row)) {
                $row[$column] = $value;
            }
        }

        if (str_contains(strtolower($sql), 'on duplicate key update') && $table === 'submissions') {
            foreach ($data[$table] as &$existing) {
                if (($existing['post_id'] ?? null) === ($row['post_id'] ?? null) && ($existing['student_username'] ?? null) === ($row['student_username'] ?? null)) {
                    $existing['note'] = $row['note'] ?? null;
                    $existing['submitted_at'] = $this->now();
                    $this->lastId = $existing['id'];
                    $this->persist($data);
                    return ['rows' => [], 'affected' => 1];
                }
            }
        }

        if (str_starts_with(strtoupper($sql), 'INSERT IGNORE') && $this->rowExists($data[$table] ?? [], $row, $columns)) {
            return ['rows' => [], 'affected' => 0];
        }

        $data[$table][] = $row;
        $this->lastId = $row[$this->autoIncrement[$table] ?? 'id'] ?? null;
        $this->persist($data);
        return ['rows' => [], 'affected' => 1];
    }

    private function update(string $sql, array $params): array
    {
        if (!preg_match('/^UPDATE ([a-z_]+) SET (.*?) WHERE (.*)$/i', $sql, $m)) {
            return ['rows' => [], 'affected' => 0];
        }
        $table = $m[1];
        $assignments = array_map('trim', explode(',', $m[2]));
        $where = $m[3];
        $data = $this->data();
        $paramIndex = 0;
        $updates = [];

        foreach ($assignments as $assignment) {
            if (!preg_match('/`?([a-z_]+)`?\s*=\s*(.+)$/i', $assignment, $am)) {
                continue;
            }
            $updates[$am[1]] = $this->valueForToken(trim($am[2]), $params, $paramIndex);
        }

        $whereParams = array_slice(array_values($params), $paramIndex);
        $affected = 0;
        foreach ($data[$table] as &$row) {
            if ($this->matchesWhere($row, $where, $whereParams)) {
                foreach ($updates as $column => $value) {
                    $row[$column] = $value;
                }
                $affected++;
            }
        }
        unset($row);

        $this->persist($data);
        return ['rows' => [], 'affected' => $affected];
    }

    private function delete(string $sql, array $params): array
    {
        if (!preg_match('/^DELETE FROM ([a-z_]+) WHERE (.*)$/i', $sql, $m)) {
            return ['rows' => [], 'affected' => 0];
        }
        $table = $m[1];
        $where = $m[2];
        $data = $this->data();

        if (str_contains(strtolower($where), 'submission_id in (select id from submissions where post_id')) {
            $postId = $params[0] ?? null;
            $ids = array_column(array_filter($data['submissions'], fn($s) => (string)($s['post_id'] ?? '') === (string)$postId), 'id');
            return $this->deleteIn($data, $table, 'submission_id', $ids);
        }
        if (str_contains(strtolower($where), 'submission_id in (select id from submissions where post_id in')) {
            $ids = $params;
            $submissionIds = array_column(array_filter($data['submissions'], fn($s) => in_array($s['post_id'] ?? null, $ids, true)), 'id');
            return $this->deleteIn($data, $table, 'submission_id', $submissionIds);
        }

        $before = count($data[$table] ?? []);
        $data[$table] = array_values(array_filter($data[$table] ?? [], fn($row) => !$this->matchesWhere($row, $where, $params)));
        $affected = $before - count($data[$table]);
        $this->persist($data);
        return ['rows' => [], 'affected' => $affected];
    }

    private function deleteIn(array &$data, string $table, string $column, array $ids): array
    {
        $before = count($data[$table] ?? []);
        $data[$table] = array_values(array_filter($data[$table] ?? [], fn($row) => !in_array($row[$column] ?? null, $ids, true)));
        $affected = $before - count($data[$table]);
        $this->persist($data);
        return ['rows' => [], 'affected' => $affected];
    }

    private function matchesWhere(array $row, string $where, array $params): bool
    {
        $where = preg_replace('/\s+LIMIT\s+\d+$/i', '', trim($where));
        $where = preg_replace('/\s+ORDER BY\s+.*$/i', '', $where);
        $orParts = preg_split('/\s+OR\s+/i', $where);
        $globalParamIndex = 0;
        foreach ($orParts as $orPart) {
            $andParts = preg_split('/\s+AND\s+/i', trim($orPart));
            $paramIndex = $globalParamIndex;
            $ok = true;
            foreach ($andParts as $part) {
                if (!$this->matchesCondition($row, trim($part, '() '), $params, $paramIndex)) {
                    $ok = false;
                }
            }
            $globalParamIndex = $paramIndex;
            if ($ok) {
                return true;
            }
        }
        return false;
    }

    private function matchesCondition(array $row, string $condition, array $params, int &$paramIndex): bool
    {
        if ($condition === '') {
            return true;
        }
        if (preg_match('/^([a-z_.`]+)\s+IS\s+NULL$/i', $condition, $m)) {
            return ($row[$this->columnName($m[1])] ?? null) === null;
        }
        if (preg_match('/^([a-z_.`]+)\s+IN\s+\((.*?)\)$/i', $condition, $m)) {
            $column = $this->columnName($m[1]);
            $values = array_map(fn($v) => trim($v, " '"), explode(',', $m[2]));
            if (str_contains($m[2], '?')) {
                $values = $params;
            }
            return in_array((string)($row[$column] ?? ''), array_map('strval', $values), true);
        }
        if (preg_match('/^LOWER\(([a-z_.`]+)\)\s*=\s*LOWER\((.+)\)$/i', $condition, $m)) {
            $expected = $this->conditionValue($m[2], $params, $paramIndex);
            return strtolower((string)($row[$this->columnName($m[1])] ?? '')) === strtolower((string)$expected);
        }
        if (preg_match('/^([a-z_.`]+)\s+REGEXP\s+(.+)$/i', $condition, $m)) {
            $pattern = (string) $this->conditionValue($m[2], $params, $paramIndex);
            return @preg_match('/' . str_replace('/', '\/', $pattern) . '/', (string)($row[$this->columnName($m[1])] ?? '')) === 1;
        }
        if (preg_match('/^([a-z_.`]+)\s*(?:!=|<>)\s*(.+)$/i', $condition, $m)) {
            $expected = $this->conditionValue($m[2], $params, $paramIndex);
            return (string)($row[$this->columnName($m[1])] ?? '') !== (string)$expected;
        }
        if (preg_match('/^([a-z_.`]+)\s*=\s*(.+)$/i', $condition, $m)) {
            $expected = $this->conditionValue($m[2], $params, $paramIndex);
            return (string)($row[$this->columnName($m[1])] ?? '') === (string)$expected;
        }
        return true;
    }

    private function conditionValue(string $token, array $params, int &$paramIndex): mixed
    {
        $token = trim($token);
        if ($token === '?') {
            return array_values($params)[$paramIndex++] ?? null;
        }
        if (str_starts_with($token, ':')) {
            return $params[$token] ?? $params[substr($token, 1)] ?? null;
        }
        return $this->sqlLiteral(trim($token, "'"));
    }

    private function valueForToken(string $token, array $params, int &$paramIndex): mixed
    {
        $token = trim($token);
        if ($token === '?') {
            return array_values($params)[$paramIndex++] ?? null;
        }
        if (str_starts_with($token, ':')) {
            return $params[$token] ?? $params[substr($token, 1)] ?? null;
        }
        if (strcasecmp($token, 'NOW()') === 0 || strcasecmp($token, 'CURRENT_TIMESTAMP') === 0) {
            return $this->now();
        }
        if (strcasecmp($token, 'NULL') === 0) {
            return null;
        }
        return $this->sqlLiteral(trim($token, "'"));
    }

    private function project(array $rows, string $columns): array
    {
        $columns = trim($columns);
        if ($columns === '*' || str_ends_with($columns, '.*')) {
            return array_values($rows);
        }

        $selected = [];
        $cols = array_map('trim', explode(',', str_replace('`', '', $columns)));
        foreach ($rows as $row) {
            $out = [];
            foreach ($cols as $col) {
                if (preg_match('/(.+?)\s+AS\s+([a-z_`]+)/i', $col, $m)) {
                    $name = trim($m[2], '`');
                    $source = $this->columnName($m[1]);
                    $out[$name] = $row[$name] ?? $row[$source] ?? null;
                } else {
                    $name = $this->columnName($col);
                    $out[$name] = $row[$name] ?? null;
                }
            }
            $selected[] = $out;
        }
        return $selected;
    }

    private function sortRows(array $rows, string $sql): array
    {
        if (preg_match('/ORDER BY ([a-z_.`]+)(?:\s+(ASC|DESC))?/i', $sql, $m)) {
            $column = $this->columnName($m[1]);
            $direction = strtoupper($m[2] ?? 'ASC');
            usort($rows, function ($a, $b) use ($column, $direction) {
                $left = $a[$column] ?? '';
                $right = $b[$column] ?? '';
                $cmp = is_numeric($left) && is_numeric($right)
                    ? ((float)$left <=> (float)$right)
                    : strcmp((string)$left, (string)$right);
                return $direction === 'DESC' ? -$cmp : $cmp;
            });
        }
        return $rows;
    }

    private function calendarEvents(string $sql, array $params, array $data): array
    {
        $rows = $data['calendar_events'];
        $lower = strtolower($sql);
        if (str_contains($lower, 'created_by = ?')) {
            $rows = array_values(array_filter($rows, fn($e) => (string)($e['created_by'] ?? '') === (string)($params[0] ?? '')));
        }
        if (str_contains($lower, 'event_date between')) {
            $start = $params[0] ?? '0000-00-00';
            $end = $params[1] ?? '9999-99-99';
            $rows = array_values(array_filter($rows, fn($e) => ($e['event_date'] ?? '') >= $start && ($e['event_date'] ?? '') <= $end));
        }
        foreach ($rows as &$row) {
            $class = $this->findOne($data['classes'], 'id', $row['class_id'] ?? null);
            $row['class_name'] = $class['name'] ?? null;
        }
        unset($row);
        if (str_contains($lower, 'count(*) as cnt')) {
            $groups = [];
            foreach ($rows as $row) {
                $groups[$row['event_date']] = ($groups[$row['event_date']] ?? 0) + 1;
            }
            return array_map(fn($date, $count) => ['event_date' => $date, 'cnt' => $count], array_keys($groups), $groups);
        }
        return $this->sortRows($rows, $sql);
    }

    private function classesWithStudentCounts(array $data): array
    {
        $rows = [];
        foreach ($data['classes'] as $class) {
            $class['students'] = count(array_filter($data['class_members'], fn($m) => ($m['class_id'] ?? null) === ($class['id'] ?? null)));
            $rows[] = $class;
        }
        return $this->sortRows($rows, 'ORDER BY created_at DESC');
    }

    private function groupCount(array $rows, string $column, string $alias): array
    {
        $counts = [];
        foreach ($rows as $row) {
            $key = $row[$column] ?? null;
            if ($key !== null) {
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }
        $out = [];
        foreach ($counts as $key => $count) {
            $out[] = [$column => $key, $alias => $count];
        }
        return $out;
    }

    private function rowExists(array $rows, array $candidate, array $columns): bool
    {
        foreach ($rows as $row) {
            $same = true;
            foreach ($columns as $column) {
                if (($row[$column] ?? null) !== ($candidate[$column] ?? null)) {
                    $same = false;
                    break;
                }
            }
            if ($same) {
                return true;
            }
        }
        return false;
    }

    private function defaultColumns(string $table): array
    {
        $now = $this->now();
        return match ($table) {
            'admin_accounts' => ['created_at' => $now],
            'authorized_people' => ['status' => 'pending', 'created_at' => $now, 'activated_at' => null],
            'calendar_events' => ['created_at' => $now],
            'classes' => ['description' => null, 'status' => 'active', 'created_at' => $now],
            'class_members', 'subject_members' => ['joined_at' => $now],
            'comments' => ['posted_at' => $now],
            'notifications' => ['time' => $now, 'is_read' => 0],
            'posts' => ['link_url' => null, 'posted_at' => $now, 'deadline' => null, 'points' => null],
            'subjects' => ['faculty' => null, 'created_at' => $now],
            'submissions' => ['submitted_at' => $now, 'score' => null, 'score_note' => null, 'scored_at' => null, 'scored_by' => null],
            default => [],
        };
    }

    private function nextNumericId(array $rows, string $key): int
    {
        $max = 0;
        foreach ($rows as $row) {
            $max = max($max, (int)($row[$key] ?? 0));
        }
        return $max + 1;
    }

    private function findOne(array $rows, string $column, mixed $value): ?array
    {
        foreach ($rows as $row) {
            if ((string)($row[$column] ?? '') === (string)$value) {
                return $row;
            }
        }
        return null;
    }

    private function columnName(string $column): string
    {
        $column = trim(str_replace('`', '', $column));
        return str_contains($column, '.') ? substr($column, strrpos($column, '.') + 1) : $column;
    }

    private function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    private function data(): array
    {
        return $this->inTransaction ? $this->transactionData : $this->loadAll();
    }

    private function persist(array $data): void
    {
        if ($this->inTransaction) {
            $this->transactionData = $data;
        } else {
            $this->saveAll($data);
        }
    }

    private function loadAll(): array
    {
        $data = [];
        foreach ($this->tables as $table) {
            $data[$table] = $this->readTable($table);
        }
        return $data;
    }

    private function saveAll(array $data): void
    {
        foreach ($this->tables as $table) {
            $this->writeTable($table, $data[$table] ?? []);
        }
    }

    private function readTable(string $table): array
    {
        $path = $this->path($table);
        if (!is_file($path)) {
            return [];
        }
        $json = file_get_contents($path);
        $rows = json_decode($json, true);
        return is_array($rows) ? $rows : [];
    }

    private function writeTable(string $table, array $rows): void
    {
        file_put_contents($this->path($table), json_encode(array_values($rows), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    private function path(string $table): string
    {
        return $this->dir . DIRECTORY_SEPARATOR . $table . '.json';
    }
}

class JsonPDOStatement extends PDOStatement
{
    private JsonPDO $pdo;
    private string $sql;
    private array $rows = [];
    private int $cursor = 0;
    private int $affected = 0;

    public function __construct(JsonPDO $pdo, string $sql)
    {
        $this->pdo = $pdo;
        $this->sql = $sql;
    }

    public function execute(?array $params = null): bool
    {
        $result = $this->pdo->run($this->sql, $params ?? []);
        $this->rows = $result['rows'] ?? [];
        $this->affected = $result['affected'] ?? 0;
        $this->cursor = 0;
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        if (!isset($this->rows[$this->cursor])) {
            return false;
        }
        return $this->formatRow($this->rows[$this->cursor++], $mode);
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        if ($mode === PDO::FETCH_COLUMN) {
            return array_map(fn($row) => reset($row), $this->rows);
        }
        return array_map(fn($row) => $this->formatRow($row, $mode), $this->rows);
    }

    public function fetchColumn(int $column = 0): mixed
    {
        $row = $this->fetch(PDO::FETCH_NUM);
        return $row === false ? false : ($row[$column] ?? false);
    }

    public function rowCount(): int
    {
        return $this->affected;
    }

    private function formatRow(array $row, int $mode): array
    {
        if ($mode === PDO::FETCH_NUM) {
            return array_values($row);
        }
        return $row;
    }
}
