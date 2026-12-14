<?php

declare(strict_types=1);

namespace App;

use PDO;
use RuntimeException;
use Throwable;

final class CatalogRepository
{
    public function __construct(private readonly PDO $pdo) {}

    public function page(array $catalog, string $search, int $page, int $perPage = 25): array
    {
        $table = $this->identifier($catalog['table']);
        $columns = array_values(array_unique(array_merge(['id'], $catalog['list'])));
        $joins = '';
        $displayColumns = [];
        foreach ($columns as $i => $column) {
            $identifier = $this->identifier($column);
            $field = $catalog['fields'][$column] ?? [];
            $displayColumns[$column] = "entry.{$identifier}";
            if (!empty($field['showRelatedNameInList'])) {
                $relation = $field['relation'];
                $alias = 'related_' . $i;
                $relatedTable = $this->identifier($relation['table']);
                $relatedId = $this->identifier($relation['value']);
                $relatedName = $this->identifier($relation['display']);
                $joins .= " LEFT JOIN {$relatedTable} {$alias} ON {$alias}.{$relatedId} = entry.{$identifier}";
                $displayColumns[$column] = "{$alias}.{$relatedName}";
            }
        }
        $select = [];
        foreach ($displayColumns as $column => $expression) {
            $select[] = $expression . ' AS ' . $this->identifier($column);
        }
        $select = implode(', ', $select);
        $searchable = array_values(array_filter($catalog['list'], static fn (string $field): bool => $field !== 'id'));
        $where = '';
        $params = [];
        if ($search !== '' && $searchable !== []) {
            $parts = [];
            foreach ($searchable as $i => $column) {
                $parts[] = 'CAST(' . $displayColumns[$column] . ' AS CHAR) LIKE :q' . $i;
                $params['q' . $i] = '%' . $search . '%';
                if (!empty($catalog['fields'][$column]['showRelatedNameInList'])) {
                    $parts[] = 'CAST(entry.' . $this->identifier($column) . ' AS CHAR) LIKE :relatedId' . $i;
                    $params['relatedId' . $i] = '%' . $search . '%';
                }
            }
            $where = ' WHERE ' . implode(' OR ', $parts);
        }

        $page = max(1, $page);
        $offset = ($page - 1) * $perPage;
        $fetchLimit = $perPage + 1;

        $query = $this->pdo->prepare("SELECT {$select} FROM {$table} entry{$joins}{$where} ORDER BY entry.id DESC LIMIT {$fetchLimit} OFFSET {$offset}");
        $query->execute($params);
        $rows = $query->fetchAll();
        $hasNext = count($rows) > $perPage;
        if ($hasNext) {
            array_pop($rows);
        }

        return [
            'rows' => $rows, 'total' => count($rows), 'page' => $page,
            'lastPage' => $page + ($hasNext ? 1 : 0), 'hasNext' => $hasNext, 'totalExact' => false,
        ];
    }

    public function find(array $catalog, int $id): ?array
    {
        $table = $this->identifier($catalog['table']);
        $query = $this->pdo->prepare("SELECT * FROM {$table} WHERE id = :id");
        $query->execute(['id' => $id]);
        return $query->fetch() ?: null;
    }

    public function save(array $catalog, array $input, ?int $id, int $operatorId, array $files = []): int
    {
        return $this->transaction(function () use ($catalog, $input, $id, $operatorId, $files): int {
            [$savedId, $changed] = $this->persist($catalog, $input, $id, $files);
            if ($changed) {
                $this->logChange($catalog, $operatorId, $id === null ? 'Creó' : 'Modificó', $savedId);
            }
            return $savedId;
        });
    }

    /** @return array{int, bool} */
    private function persist(array $catalog, array $input, ?int $id, array $files): array
    {
        $values = [];
        foreach ($catalog['fields'] as $name => $field) {
            $column = (string) ($field['column'] ?? $name);
            $type = (string) ($field['type'] ?? 'text');

            if ($type === 'file') {
                $file = $files[$name] ?? null;
                $error = is_array($file) ? (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
                if ($error === UPLOAD_ERR_NO_FILE) {
                    if (($field['required'] ?? false) && $id === null) {
                        throw new RuntimeException('El campo “' . $field['label'] . '” es obligatorio.');
                    }
                    continue;
                }
                $values[$column] = $this->storeUploadedImage($file, $field);
                continue;
            }

            if ($catalog['table'] === 'usuarios' && $column === 'password') {
                $value = $input[$name] ?? '';
                if (!is_string($value)) {
                    throw new RuntimeException('La contraseña no es válida.');
                }
            } elseif ($type === 'checkbox') {
                $value = isset($input[$name]) ? (string) ($field['checkedValue'] ?? '1') : (string) ($field['uncheckedValue'] ?? '0');
            } else {
                $value = isset($input[$name]) && is_scalar($input[$name]) ? trim((string) $input[$name]) : '';
            }
            if (($field['required'] ?? false) && $value === '' && !($id && ($field['writeOnly'] ?? false))) {
                throw new RuntimeException('El campo “' . $field['label'] . '” es obligatorio.');
            }
            if ($type === 'select' && $value !== '') {
                $allowedOptions = array_map('strval', array_keys((array) ($field['options'] ?? [])));
                $validOption = false;
                if ($field['caseInsensitiveOptions'] ?? false) {
                    foreach ($allowedOptions as $option) {
                        if (strcasecmp($option, $value) !== 0) continue;
                        // Persiste siempre la grafía canónica declarada por el catálogo.
                        $value = $option;
                        $validOption = true;
                        break;
                    }
                } else {
                    $validOption = in_array($value, $allowedOptions, true);
                }
                if (!$validOption) {
                    throw new RuntimeException('Selecciona un valor válido para “' . $field['label'] . '”.');
                }
            }
            if ($id && ($field['writeOnly'] ?? false) && $value === '') {
                continue;
            }
            $values[$column] = $value === '' ? null : $value;
        }

        if ($id === null) {
            foreach (($catalog['defaults'] ?? []) as $name => $value) {
                if (!is_array($value) && !isset($values[$name])) {
                    $values[$name] = $value;
                }
            }
        }

        if ($values === []) {
            throw new RuntimeException('No hay datos para guardar.');
        }

        if ($catalog['table'] === 'usuarios' && (array_key_exists('email', $values) || isset($values['password']))) {
            $this->prepareUserPassword($values, $id);
        }
        $table = $this->identifier($catalog['table']);
        if ($id !== null) {
            $assignments = [];
            $params = [];
            foreach ($values as $name => $value) {
                $parameter = 'value_' . count($params);
                $assignments[] = $this->identifier($name) . ' = :' . $parameter;
                $params[$parameter] = $value;
            }
            $params['record_id'] = $id;
            $query = $this->pdo->prepare("UPDATE {$table} SET " . implode(', ', $assignments) . ' WHERE id = :record_id');
            $query->execute($params);
            return [$id, $query->rowCount() > 0];
        }

        $sqlDefaults = [];
        foreach (($catalog['defaults'] ?? []) as $name => $value) {
            if (is_array($value) && isset($value['sql'])) {
                $sqlDefaults[$name] = $value['sql'];
            }
        }
        $columns = array_merge(array_keys($values), array_keys($sqlDefaults));
        $params = [];
        $placeholders = [];
        foreach ($columns as $name) {
            if (isset($sqlDefaults[$name])) {
                $placeholders[] = $sqlDefaults[$name];
                continue;
            }
            $parameter = 'value_' . count($params);
            $placeholders[] = ':' . $parameter;
            $params[$parameter] = $values[$name];
        }
        $query = $this->pdo->prepare(
            "INSERT INTO {$table} (" . implode(', ', array_map([$this, 'identifier'], $columns)) . ') VALUES (' . implode(', ', $placeholders) . ')'
        );
        $query->execute($params);
        return [(int) $this->pdo->lastInsertId(), true];
    }

    private function prepareUserPassword(array &$values, ?int $id): void
    {
        $current = [];
        if ($id !== null) {
            $query = $this->pdo->prepare('SELECT email, password FROM usuarios WHERE id = :id FOR UPDATE');
            $query->execute(['id' => $id]);
            $current = $query->fetch();
            if (!$current) {
                throw new RuntimeException('El usuario ya no existe.');
            }
        }

        $oldEmail = (string) ($current['email'] ?? '');
        $email = array_key_exists('email', $values) ? (string) $values['email'] : $oldEmail;
        $plainPassword = $values['password'] ?? '';
        if ($plainPassword === '') {
            if ($email !== $oldEmail && preg_match('/^[a-f0-9]{40}$/iD', (string) ($current['password'] ?? ''))) {
                throw new RuntimeException('Al cambiar el correo, captura una contraseña para conservar el acceso en ambos sistemas.');
            }
            return;
        }
        if (strlen($plainPassword) > 4096 || trim($plainPassword) === '') {
            throw new RuntimeException('Captura una contraseña válida de hasta 4096 bytes.');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Captura un correo válido para guardar la contraseña.');
        }
        $values['password'] = AuthService::legacyPasswordHash($email, $plainPassword);
    }

    /**
     * Guarda el usuario y las empresas que puede utilizar en facturación como
     * una sola operación. Si alguna relación no es válida no se modifica nada.
     *
     * @param array<int, mixed> $companyRelations Tipos de relación por ID de empresa.
     */
    public function saveUserWithCompanies(
        array $catalog,
        array $input,
        ?int $id,
        array $files,
        array $companyRelations,
        int $operatorId,
    ): int {
        return $this->transaction(function () use ($catalog, $input, $id, $files, $companyRelations, $operatorId): int {
            [$savedId, $changed] = $this->persist($catalog, $input, $id, $files);
            $relationsChanged = $this->syncUserCompanies($savedId, $companyRelations, $operatorId);
            if ($changed || $relationsChanged) {
                $this->logChange($catalog, $operatorId, $id === null ? 'Creó' : 'Modificó', $savedId);
            }
            return $savedId;
        });
    }

    /** @return list<array{id: int, razon: string, rfc: string, tipo_rel: int}> */
    public function userCompanyOptions(?int $userId): array
    {
        $query = $this->pdo->prepare(<<<'SQL'
            SELECT e.id, COALESCE(NULLIF(TRIM(e.razon), ''), CONCAT('Empresa ', e.id)) AS razon,
                   COALESCE(e.rfc, '') AS rfc,
                   COALESCE((
                       SELECT MAX(CASE WHEN ce.tipo_rel = 2 THEN 2 ELSE 1 END)
                         FROM cliente_empresa ce
                        WHERE ce.id_empresa = e.id AND ce.id_usuario = :user_id
                   ), 0) AS tipo_rel
              FROM empresas e
             ORDER BY razon, e.id
            SQL);
        $query->execute(['user_id' => max(0, (int) $userId)]);
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'razon' => (string) $row['razon'],
            'rfc' => (string) $row['rfc'],
            'tipo_rel' => (int) $row['tipo_rel'],
        ], $query->fetchAll());
    }

    /** @param array<int, mixed> $companyRelations */
    private function syncUserCompanies(int $userId, array $companyRelations, int $operatorId): bool
    {
        if ($userId <= 0 || $operatorId <= 0) {
            throw new RuntimeException('No fue posible identificar al usuario o al operador.');
        }

        $relations = [];
        foreach ($companyRelations as $companyId => $type) {
            if (!is_int($companyId) || $companyId <= 0
                || !in_array($type, ['0', '1', '2', 0, 1, 2], true)) {
                throw new RuntimeException('La selección contiene una empresa o un tipo de relación no válido.');
            }
            $relations[$companyId] = (int) $type;
        }
        $selected = array_keys(array_filter($relations));

        if ($selected !== []) {
            $placeholders = implode(',', array_fill(0, count($selected), '?'));
            $query = $this->pdo->prepare("SELECT id FROM empresas WHERE id IN ({$placeholders})");
            $query->execute($selected);
            $existingCompanies = array_map('intval', $query->fetchAll(PDO::FETCH_COLUMN));
            sort($existingCompanies);
            $validatedSelection = $selected;
            sort($validatedSelection);
            if ($existingCompanies !== $validatedSelection) {
                throw new RuntimeException('Una o más empresas seleccionadas ya no existen. Actualiza la página e inténtalo otra vez.');
            }
        }

        $query = $this->pdo->prepare('SELECT id_empresa FROM cliente_empresa WHERE id_usuario = :user FOR UPDATE');
        $query->execute(['user' => $userId]);
        $current = array_map('intval', $query->fetchAll(PDO::FETCH_COLUMN));
        $toDelete = array_values(array_intersect($current, array_keys($relations, 0, true)));
        $toInsert = array_values(array_diff($selected, $current));
        $toUpdate = array_values(array_unique(array_intersect($selected, $current)));
        $changed = $toDelete !== [] || $toInsert !== [];

        if ($toDelete !== []) {
            $placeholders = implode(',', array_fill(0, count($toDelete), '?'));
            $delete = $this->pdo->prepare(
                "DELETE FROM cliente_empresa WHERE id_usuario = ? AND id_empresa IN ({$placeholders})"
            );
            $delete->execute(array_merge([$userId], $toDelete));
        }

        if ($toInsert !== []) {
            $insert = $this->pdo->prepare(
                'INSERT INTO cliente_empresa (id_usuario, id_empresa, tipo_rel, usuario_crea, fecha_crea)
                 VALUES (:user, :company, :type, :operator, NOW())'
            );
            foreach ($toInsert as $companyId) {
                $insert->execute([
                    'user' => $userId, 'company' => $companyId,
                    'type' => $relations[$companyId], 'operator' => $operatorId,
                ]);
            }
        }

        if ($toUpdate !== []) {
            $update = $this->pdo->prepare(
                'UPDATE cliente_empresa SET tipo_rel = ? WHERE id_usuario = ? AND id_empresa = ? AND NOT (tipo_rel <=> ?)'
            );
            foreach ($toUpdate as $companyId) {
                $type = $relations[$companyId];
                $update->execute([$type, $userId, $companyId, $type]);
                $changed = $changed || $update->rowCount() > 0;
            }
        }
        return $changed;
    }

    private function storeUploadedImage(mixed $file, array $field): string
    {
        if (!is_array($file)) {
            throw new RuntimeException('La imagen recibida no es válida.');
        }

        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            throw new RuntimeException('No fue posible cargar la imagen del cliente.');
        }

        $temporaryPath = (string) ($file['tmp_name'] ?? '');
        $size = (int) ($file['size'] ?? 0);
        if ($temporaryPath === '' || !is_uploaded_file($temporaryPath) || $size <= 0 || $size > 5 * 1024 * 1024) {
            throw new RuntimeException('La imagen debe ser un archivo válido de hasta 5 MB.');
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($temporaryPath);
        $extensions = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
        ];
        if (!is_string($mime) || !isset($extensions[$mime])) {
            throw new RuntimeException('La imagen debe estar en formato JPG, PNG, WebP o GIF.');
        }

        $directory = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($field['uploadDirectory'] ?? 'catalogs')) ?: 'catalogs';
        $relativeDirectory = 'assets/uploads/' . $directory;
        $absoluteDirectory = APP_ROOT . '/' . $relativeDirectory;
        if (!is_dir($absoluteDirectory) && !mkdir($absoluteDirectory, 0775, true) && !is_dir($absoluteDirectory)) {
            throw new RuntimeException('No fue posible preparar la carpeta para imágenes.');
        }

        $filename = bin2hex(random_bytes(16)) . '.' . $extensions[$mime];
        if (!move_uploaded_file($temporaryPath, $absoluteDirectory . '/' . $filename)) {
            throw new RuntimeException('No fue posible guardar la imagen del cliente.');
        }

        return \app_url($relativeDirectory . '/' . $filename);
    }

    public function delete(array $catalog, int $id, int $operatorId): void
    {
        $this->transaction(function () use ($catalog, $id, $operatorId): void {
            $table = $this->identifier($catalog['table']);
            $query = $this->pdo->prepare("DELETE FROM {$table} WHERE id = :id");
            $query->execute(['id' => $id]);
            if ($query->rowCount() === 0) {
                throw new RuntimeException('El registro ya no existe.');
            }
            $this->logChange($catalog, $operatorId, 'Eliminó', $id);
        });
    }

    private function logChange(array $catalog, int $operatorId, string $action, int $id): void
    {
        $module = 'Catálogos / ' . ($catalog['label'] ?? $catalog['table']);
        GeneralLog::record($this->pdo, $operatorId, $module, $action . ' el registro #' . $id . '.');
    }

    private function transaction(callable $operation): mixed
    {
        $startedTransaction = !$this->pdo->inTransaction();
        if ($startedTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $result = $operation();
            if ($startedTransaction) {
                $this->pdo->commit();
            }
            return $result;
        } catch (Throwable $exception) {
            if ($startedTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function options(array $relation): array
    {
        $table = $this->identifier($relation['table']);
        $value = $this->identifier($relation['value']);
        $display = $this->identifier($relation['display']);
        $query = $this->pdo->query("SELECT {$value} AS option_value, {$display} AS option_label FROM {$table} ORDER BY {$display} LIMIT 5000");
        return $query->fetchAll();
    }

    public function count(array $catalog): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $this->identifier($catalog['table']))->fetchColumn();
    }

    private function identifier(string $name): string
    {
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $name)) {
            throw new RuntimeException('Identificador de base de datos no permitido.');
        }
        return '`' . $name . '`';
    }
}
