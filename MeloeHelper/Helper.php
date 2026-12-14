<?php

declare(strict_types=1);

$databaseBootstrap = __DIR__ . '/database.php';
$localOnlyMode = !is_file($databaseBootstrap);
if ($localOnlyMode) {
    if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
        http_response_code(403);
        exit('Helper is available only from this computer until database.php is configured.');
    }
    if (session_status() !== PHP_SESSION_ACTIVE) {
        $isHttps = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && $_SERVER['HTTPS'] !== 'off';
        session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => $isHttps]);
        session_start();
    }
} else {
    require_once $databaseBootstrap;
    if (!function_exists('requireAdmin')) {
        http_response_code(500);
        exit('database.php must define requireAdmin().');
    }
    requireAdmin();
}
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (!function_exists('escapeHtml')) {
    function escapeHtml(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('csrfToken')) {
    function csrfToken(): string
    {
        if (!isset($_SESSION['helper_csrf_token']) || !is_string($_SESSION['helper_csrf_token'])) {
            $_SESSION['helper_csrf_token'] = bin2hex(random_bytes(32));
        }

        return $_SESSION['helper_csrf_token'];
    }
}

if (!function_exists('verifyCsrfToken')) {
    function verifyCsrfToken(mixed $token): bool
    {
        return is_string($token)
            && isset($_SESSION['helper_csrf_token'])
            && is_string($_SESSION['helper_csrf_token'])
            && hash_equals($_SESSION['helper_csrf_token'], $token);
    }
}

$spreadsheetError = '';
if (!is_file(__DIR__ . '/vendor/autoload.php')) {
    $spreadsheetError = 'Chưa cài thư viện. Hãy chạy composer install.';
} elseif (!extension_loaded('zip') || !extension_loaded('gd')) {
    $spreadsheetError = 'Hãy bật extension zip và gd trong php.ini để xử lý tệp Excel.';
}

const HELPER_MAX_UPLOAD_BYTES = 10 * 1024 * 1024;
const HELPER_MAX_ROWS = 5000;
const HELPER_MAX_COLUMNS = 100;

$providedJsonSources = [
    'hanghoa_NgoHoangKhang' => 'bh_NgoHoangKhang.hanghoa_NgoHoangKhang.json',
    'hoadon_NgoHoangKhang' => 'bh_NgoHoangKhang.hoadon_NgoHoangKhang.json',
    'cthd_NgoHoangKhang' => 'bh_NgoHoangKhang.cthd_NgoHoangKhang.json',
];

if ($spreadsheetError === '') {
    final class HelperImportReadFilter implements \PhpOffice\PhpSpreadsheet\Reader\IReadFilter
    {
        public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
        {
            return $row <= HELPER_MAX_ROWS + 1
                && \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($columnAddress) <= HELPER_MAX_COLUMNS;
        }
    }
}

function helperSafeCsvValue(string $value): string
{
    return !is_numeric($value) && preg_match('/^[\x00-\x20]*[=+\-@]/', $value) === 1
        ? "'" . $value
        : $value;
}

function helperConnection(string $dsn, string $username, string $password): PDO
{
    if ($dsn === '') {
        throw new RuntimeException('Vui lòng nhập PDO DSN.');
    }

    return new PDO(
        $dsn,
        $username !== '' ? $username : null,
        $password !== '' ? $password : null,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
}

function helperQuoteIdentifier(string $identifier, string $driver): string
{
    if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $identifier) !== 1) {
        throw new RuntimeException('Tên bảng và tên cột SQL chỉ được chứa chữ cái, chữ số và dấu gạch dưới; ký tự đầu phải là chữ cái hoặc dấu gạch dưới.');
    }

    if ($driver === 'mysql') {
        return '`' . $identifier . '`';
    }
    if ($driver === 'sqlsrv') {
        return '[' . $identifier . ']';
    }
    if (in_array($driver, ['pgsql', 'sqlite'], true)) {
        return '"' . $identifier . '"';
    }

    throw new RuntimeException('Trình điều khiển PDO này chưa được hỗ trợ để nhập vào bảng SQL.');
}

function helperImportRows(string $temporaryPath, string $extension): array
{
    $reader = $extension === 'csv'
        ? new \PhpOffice\PhpSpreadsheet\Reader\Csv()
        : new \PhpOffice\PhpSpreadsheet\Reader\Xlsx();
    $reader->setReadDataOnly(true);

    $worksheets = $reader->listWorksheetInfo($temporaryPath);
    $worksheetInfo = $worksheets[0] ?? null;
    if (
        !is_array($worksheetInfo)
        || ($worksheetInfo['totalRows'] ?? 0) > HELPER_MAX_ROWS + 1
        || ($worksheetInfo['totalColumns'] ?? 0) > HELPER_MAX_COLUMNS
    ) {
        throw new RuntimeException('Tệp phải có tối đa 5.000 dòng dữ liệu và 100 cột trong trang tính đầu tiên.');
    }

    $reader->setReadFilter(new HelperImportReadFilter());
    $spreadsheet = $reader->load($temporaryPath);
    $sheet = $spreadsheet->getSheet(0);
    $lastColumn = $sheet->getHighestDataColumn();
    $lastColumnIndex = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($lastColumn);
    if ($lastColumnIndex > HELPER_MAX_COLUMNS) {
        throw new RuntimeException('Tệp vượt quá giới hạn 100 cột.');
    }

    $headerCells = $sheet->rangeToArray('A1:' . $lastColumn . '1', null, true, true, false)[0] ?? [];
    $headers = [];
    $seenHeaders = [];
    foreach ($headerCells as $header) {
        if ($header instanceof \PhpOffice\PhpSpreadsheet\RichText\RichText) {
            $header = $header->getPlainText();
        }
        $header = is_scalar($header) ? trim((string) $header) : '';
        if ($header === '') {
            throw new RuntimeException('Mỗi cột cần có tên ở dòng đầu tiên của tệp.');
        }
        if (isset($seenHeaders[$header])) {
            throw new RuntimeException('Tên cột bị trùng: ' . $header);
        }
        $seenHeaders[$header] = true;
        $headers[] = $header;
    }

    if ($headers === []) {
        throw new RuntimeException('Không tìm thấy tiêu đề cột trong tệp.');
    }

    $rows = [];
    $lastRow = min($sheet->getHighestDataRow(), HELPER_MAX_ROWS + 1);
    for ($rowNumber = 2; $rowNumber <= $lastRow; $rowNumber++) {
        $cells = $sheet->rangeToArray('A' . $rowNumber . ':' . $lastColumn . $rowNumber, null, true, true, false)[0] ?? [];
        $row = [];
        $hasData = false;
        foreach ($headers as $index => $header) {
            $value = $cells[$index] ?? null;
            if ($value instanceof \PhpOffice\PhpSpreadsheet\RichText\RichText) {
                $value = $value->getPlainText();
            } elseif ($value instanceof DateTimeInterface) {
                $value = $value->format('Y-m-d H:i:s');
            } elseif (!is_scalar($value) && $value !== null) {
                $value = (string) $value;
            }
            $row[$header] = $value;
            $hasData = $hasData || ($value !== null && $value !== '');
        }
        if ($hasData) {
            $rows[] = $row;
        }
    }

    $spreadsheet->disconnectWorksheets();
    if ($rows === []) {
        throw new RuntimeException('Tệp không có dòng dữ liệu để nhập.');
    }

    return [$headers, $rows];
}

function helperImportProvidedJson(array $sources): array
{
    $pendingDocuments = [];
    foreach ($sources as $collectionName => $fileName) {
        $path = __DIR__ . DIRECTORY_SEPARATOR . 'json' . DIRECTORY_SEPARATOR . $fileName;
        $fileSize = is_file($path) && !is_link($path) ? filesize($path) : false;
        if (!is_int($fileSize) || $fileSize > HELPER_MAX_UPLOAD_BYTES) {
            throw new RuntimeException('Không tìm thấy tệp JSON hợp lệ: ' . $fileName);
        }

        $contents = file_get_contents($path);
        if (!is_string($contents)) {
            throw new RuntimeException('Không thể đọc tệp JSON: ' . $fileName);
        }
        $records = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($records) || !array_is_list($records) || $records === [] || count($records) > HELPER_MAX_ROWS) {
            throw new RuntimeException('Tệp JSON phải là danh sách có từ 1 đến 5.000 document: ' . $fileName);
        }

        $documents = [];
        $seenIds = [];
        foreach ($records as $record) {
            if (!is_array($record) || !isset($record['_id'])) {
                throw new RuntimeException('Document JSON thiếu _id trong tệp: ' . $fileName);
            }
            $documentJson = json_encode($record, JSON_THROW_ON_ERROR);
            $document = \MongoDB\BSON\Document::fromJSON($documentJson)->toPHP();
            if (!$document instanceof stdClass || !$document->_id instanceof \MongoDB\BSON\ObjectId) {
                throw new RuntimeException('Document JSON cần có _id dạng ObjectId trong tệp: ' . $fileName);
            }
            $documentId = (string) $document->_id;
            if (isset($seenIds[$documentId])) {
                throw new RuntimeException('Tệp JSON có _id bị trùng: ' . $fileName);
            }
            $seenIds[$documentId] = true;
            $documents[] = $document;
        }
        $pendingDocuments[$collectionName] = $documents;
    }

    $client = new \MongoDB\Client(getenv('MONGODB_URI') ?: 'mongodb://127.0.0.1:27017');
    $database = $client->selectDatabase(getenv('MONGODB_DATABASE') ?: 'bh_NgoHoangKhang');
    $counts = [];
    foreach ($pendingDocuments as $collectionName => $documents) {
        $collection = $database->selectCollection($collectionName);
        $inserted = 0;
        foreach ($documents as $document) {
            $fields = get_object_vars($document);
            unset($fields['_id']);
            $result = $collection->updateOne(
                ['_id' => $document->_id],
                ['$setOnInsert' => $fields],
                ['upsert' => true]
            );
            $inserted += $result->getUpsertedCount();
        }
        $counts[$collectionName] = [
            'inserted' => $inserted,
            'existing' => count($documents) - $inserted,
        ];
    }

    return $counts;
}

function helperMongoValueForCell(mixed $value): string
{
    if ($value === null) {
        return '';
    }
    if ($value instanceof \MongoDB\BSON\ObjectId) {
        return (string) $value;
    }
    if ($value instanceof \MongoDB\BSON\UTCDateTime) {
        $date = $value->toDateTime();
        $date->setTimezone(new DateTimeZone('UTC'));
        return $date->format('Y-m-d H:i:s');
    }
    if ($value instanceof \MongoDB\Model\BSONDocument || $value instanceof \MongoDB\Model\BSONArray) {
        $value = $value->getArrayCopy();
    } elseif ($value instanceof stdClass) {
        $value = get_object_vars($value);
    }

    if (is_array($value)) {
        foreach ($value as $key => $nestedValue) {
            $value[$key] = helperMongoValueForCell($nestedValue);
        }

        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
    if (is_scalar($value)) {
        return (string) $value;
    }
    if ($value instanceof Stringable) {
        return (string) $value;
    }

    throw new RuntimeException('Không thể chuyển kiểu dữ liệu MongoDB này sang Excel.');
}

function helperSendMongoExport(string $collectionName, string $format, array $allowedCollections): never
{
    if (!in_array($collectionName, $allowedCollections, true)) {
        throw new RuntimeException('Collection MongoDB không hợp lệ.');
    }

    $client = new \MongoDB\Client(getenv('MONGODB_URI') ?: 'mongodb://127.0.0.1:27017');
    $database = $client->selectDatabase(getenv('MONGODB_DATABASE') ?: 'bh_NgoHoangKhang');
    $cursor = $database->selectCollection($collectionName)->find([], [
        'sort' => ['_id' => 1],
        'limit' => HELPER_MAX_ROWS + 1,
    ]);

    $documents = [];
    $columns = [];
    foreach ($cursor as $document) {
        if (count($documents) >= HELPER_MAX_ROWS) {
            throw new RuntimeException('Collection vượt quá giới hạn 5.000 document. Hãy chia nhỏ dữ liệu rồi thử lại.');
        }
        $fields = $document->getArrayCopy();
        foreach (array_keys($fields) as $field) {
            if (!in_array((string) $field, $columns, true)) {
                $columns[] = (string) $field;
            }
        }
        $documents[] = $fields;
    }
    if ($documents === []) {
        throw new RuntimeException('Collection MongoDB này chưa có dữ liệu để xuất.');
    }

    $rows = [];
    foreach ($documents as $document) {
        $row = [];
        foreach ($columns as $column) {
            $row[] = helperMongoValueForCell($document[$column] ?? null);
        }
        $rows[] = $row;
    }

    helperSendTabularExport(
        $columns,
        $rows,
        $format,
        'mongodb-' . $collectionName . '-' . date('Ymd-His'),
        'MongoDB Data'
    );
}

function helperSendTabularExport(array $columns, array $rows, string $format, string $filename, string $sheetTitle): never
{
    if ($format === 'csv') {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '.csv"');
        $output = fopen('php://output', 'wb');
        if ($output === false) {
            throw new RuntimeException('Không thể tạo tệp CSV để tải xuống.');
        }
        fwrite($output, "\xEF\xBB\xBF");
        fputcsv($output, array_map('helperSafeCsvValue', $columns), ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($output, array_map('helperSafeCsvValue', $row), ',', '"', '');
        }
        fclose($output);
        exit;
    }

    $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle($sheetTitle);
    foreach (array_merge([$columns], $rows) as $rowIndex => $row) {
        foreach ($row as $columnIndex => $value) {
            $cell = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($columnIndex + 1) . ($rowIndex + 1);
            $sheet->setCellValueExplicit($cell, (string) $value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        }
    }

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '.xlsx"');
    header('Cache-Control: max-age=0');
    (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet))->save('php://output');
    $spreadsheet->disconnectWorksheets();
    exit;
}

function helperSendExport(PDO $connection, string $query, string $format): never
{
    $query = trim($query);
    if (
        preg_match('/^SELECT\b/i', $query) !== 1
        || str_contains($query, ';')
        || preg_match('/--|\/\*|#/', $query) === 1
    ) {
        throw new RuntimeException('Chỉ chấp nhận một câu lệnh SELECT, không có dấu chấm phẩy hoặc chú thích SQL. Hãy dùng tài khoản chỉ có quyền đọc.');
    }

    $statement = $connection->query($query);
    $columns = [];
    for ($index = 0; $index < $statement->columnCount(); $index++) {
        $metadata = $statement->getColumnMeta($index);
        if (!is_array($metadata) || !isset($metadata['name'])) {
            throw new RuntimeException('Không thể đọc tên cột từ kết quả truy vấn.');
        }
        $columns[] = (string) $metadata['name'];
    }
    if ($columns === []) {
        throw new RuntimeException('Truy vấn không trả về cột dữ liệu.');
    }

    $rows = [];
    while (($row = $statement->fetch(PDO::FETCH_NUM)) !== false) {
        if (count($rows) >= HELPER_MAX_ROWS) {
            throw new RuntimeException('Kết quả vượt quá giới hạn 5.000 dòng. Hãy thu hẹp truy vấn rồi thử lại.');
        }
        foreach ($row as &$value) {
            if (is_resource($value)) {
                $value = stream_get_contents($value);
            } elseif ($value !== null && !is_scalar($value)) {
                $value = (string) $value;
            }
            $value = $value === null ? '' : (string) $value;
        }
        unset($value);
        $rows[] = $row;
    }

    helperSendTabularExport($columns, $rows, $format, 'sql-export-' . date('Ymd-His'), 'SQL Data');
}

$errors = [];
$success = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Phiên thao tác không hợp lệ. Vui lòng tải lại trang.';
    } else {
        $action = isset($_POST['action']) && is_string($_POST['action']) ? $_POST['action'] : '';
        try {
            if ($action === 'export') {
                if ($spreadsheetError !== '') {
                    throw new RuntimeException($spreadsheetError);
                }
                $exportDsn = isset($_POST['dsn']) && is_string($_POST['dsn']) ? trim($_POST['dsn']) : '';
                $exportQuery = isset($_POST['query']) && is_string($_POST['query']) ? trim($_POST['query']) : '';
                $format = isset($_POST['format']) && $_POST['format'] === 'csv' ? 'csv' : 'xlsx';
                helperSendExport(
                    helperConnection(
                        $exportDsn,
                        isset($_POST['username']) && is_string($_POST['username']) ? trim($_POST['username']) : '',
                        isset($_POST['password']) && is_string($_POST['password']) ? $_POST['password'] : ''
                    ),
                    $exportQuery,
                    $format
                );
            } elseif ($action === 'export_mongo') {
                if ($spreadsheetError !== '') {
                    throw new RuntimeException($spreadsheetError);
                }
                $collectionName = isset($_POST['mongo_export_collection']) && is_string($_POST['mongo_export_collection'])
                    ? $_POST['mongo_export_collection']
                    : '';
                $format = isset($_POST['format']) && $_POST['format'] === 'csv' ? 'csv' : 'xlsx';
                helperSendMongoExport($collectionName, $format, array_keys($providedJsonSources));
            } elseif ($action === 'sync_json') {
                if (($_POST['confirm_json_import'] ?? '') !== 'yes') {
                    throw new RuntimeException('Vui lòng xác nhận trước khi nhập các tệp JSON.');
                }
                $importCounts = helperImportProvidedJson($providedJsonSources);
                $importSummary = [];
                $insertedTotal = 0;
                $existingTotal = 0;
                foreach ($importCounts as $collectionName => $counts) {
                    $insertedTotal += $counts['inserted'];
                    $existingTotal += $counts['existing'];
                    $importSummary[] = $collectionName . ': ' . $counts['inserted'] . ' thêm mới';
                }
                $success = 'Đã thêm ' . $insertedTotal . ' document mới; giữ nguyên ' . $existingTotal . ' document đã có. ' . implode(' · ', $importSummary) . '.';
            } elseif ($action === 'import_sql' || $action === 'import_mongo') {
                if ($spreadsheetError !== '') {
                    throw new RuntimeException($spreadsheetError);
                }
                $file = $_FILES['spreadsheet'] ?? null;
                if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null)) {
                    throw new RuntimeException('Vui lòng chọn tệp XLSX hoặc CSV hợp lệ để tải lên.');
                }
                if (($file['size'] ?? 0) > HELPER_MAX_UPLOAD_BYTES) {
                    throw new RuntimeException('Tệp tải lên không được vượt quá 10 MB.');
                }
                $extension = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
                if (!in_array($extension, ['xlsx', 'csv'], true)) {
                    throw new RuntimeException('Chỉ chấp nhận tệp XLSX hoặc CSV.');
                }

                [$headers, $rows] = helperImportRows($file['tmp_name'], $extension);
                if ($action === 'import_sql') {
                    $importDsn = isset($_POST['dsn']) && is_string($_POST['dsn']) ? trim($_POST['dsn']) : '';
                    $importTable = isset($_POST['table']) && is_string($_POST['table']) ? trim($_POST['table']) : '';
                    $connection = helperConnection(
                        $importDsn,
                        isset($_POST['username']) && is_string($_POST['username']) ? trim($_POST['username']) : '',
                        isset($_POST['password']) && is_string($_POST['password']) ? $_POST['password'] : ''
                    );
                    $driver = (string) $connection->getAttribute(PDO::ATTR_DRIVER_NAME);
                    $quotedTable = helperQuoteIdentifier($importTable, $driver);
                    $quotedColumns = array_map(static fn(string $header): string => helperQuoteIdentifier($header, $driver), $headers);
                    $placeholders = implode(', ', array_fill(0, count($headers), '?'));
                    $insert = $connection->prepare(
                        'INSERT INTO ' . $quotedTable . ' (' . implode(', ', $quotedColumns) . ') VALUES (' . $placeholders . ')'
                    );
                    $connection->beginTransaction();
                    foreach ($rows as $row) {
                        $insert->execute(array_values($row));
                    }
                    $connection->commit();
                    $success = 'Đã nhập ' . count($rows) . ' dòng vào bảng ' . $importTable . '.';
                } else {
                    $mongoUri = isset($_POST['mongo_uri']) && is_string($_POST['mongo_uri']) ? trim($_POST['mongo_uri']) : '';
                    $mongoDatabase = isset($_POST['mongo_database']) && is_string($_POST['mongo_database']) ? trim($_POST['mongo_database']) : '';
                    $mongoCollection = isset($_POST['mongo_collection']) && is_string($_POST['mongo_collection']) ? trim($_POST['mongo_collection']) : '';
                    if ($mongoUri === '' || $mongoDatabase === '' || $mongoCollection === '') {
                        throw new RuntimeException('Vui lòng nhập MongoDB URI, database và collection.');
                    }
                    if (
                        str_contains($mongoDatabase, "\0")
                        || str_contains($mongoCollection, "\0")
                        || str_contains($mongoCollection, '.')
                        || str_starts_with($mongoCollection, '$')
                    ) {
                        throw new RuntimeException('Tên database hoặc collection không hợp lệ.');
                    }

                    $documents = [];
                    foreach ($rows as $row) {
                        $document = new stdClass();
                        foreach ($row as $header => $value) {
                            if (str_contains($header, "\0") || str_contains($header, '.') || str_starts_with($header, '$')) {
                                throw new RuntimeException('Tên cột MongoDB không được chứa dấu chấm, bắt đầu bằng $ hoặc có ký tự NUL.');
                            }
                            $document->{$header} = $value;
                        }
                        $documents[] = $document;
                    }
                    $client = new \MongoDB\Client($mongoUri);
                    $result = $client->selectCollection($mongoDatabase, $mongoCollection)->insertMany($documents);
                    $success = 'Đã nhập ' . $result->getInsertedCount() . ' tài liệu vào ' . $mongoDatabase . '.' . $mongoCollection . '.';
                }
            } else {
                throw new RuntimeException('Thao tác không hợp lệ.');
            }
        } catch (PDOException | RuntimeException | JsonException | \MongoDB\Exception\Exception | \MongoDB\Driver\Exception\Exception $error) {
            if (isset($connection) && $connection instanceof PDO && $connection->inTransaction()) {
                $connection->rollBack();
            }
            $errors[] = $error->getMessage();
        }
    }
}

?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>SQL & Excel Helper</title>
    <link rel="stylesheet" href="style/style.css">
</head>
<body class="helper-page">
    <header class="management-header helper-header">
        <div>
            <p class="helper-eyebrow">DATA WORKSPACE</p>
            <h1>SQL &amp; Excel Helper</h1>
        </div>
        <nav class="management-toolbar">
            <?php if (!$localOnlyMode): ?>
                <a class="management-button" href="manage.php">Quản lý dữ liệu</a>
            <?php endif; ?>
        </nav>
    </header>

    <main class="helper-wrap">
        <section class="helper-intro">
            <p class="helper-eyebrow">IMPORT · EXPORT · CONVERT</p>
            <h2>Chuyển dữ liệu giữa SQL, Excel và MongoDB</h2>
            <p>Kết nối theo từng thao tác. Thông tin kết nối không được lưu lại.</p>
        </section>

        <?php if ($localOnlyMode): ?>
            <p class="helper-local-warning" role="note">Chưa có <code>database.php</code>: trang đang ở chế độ chỉ truy cập từ máy này.</p>
        <?php endif; ?>
        <?php if ($spreadsheetError !== ''): ?>
            <p class="management-message error" role="alert"><?= escapeHtml($spreadsheetError) ?></p>
        <?php endif; ?>
        <?php foreach ($errors as $error): ?>
            <p class="management-message error" role="alert"><?= escapeHtml($error) ?></p>
        <?php endforeach; ?>
        <?php if ($success !== ''): ?>
            <p class="management-message" role="status"><?= escapeHtml($success) ?></p>
        <?php endif; ?>

        <section class="helper-card">
            <div class="helper-card-heading">
                <span class="helper-step">01</span>
                <div>
                <p class="helper-eyebrow">SQL / MONGODB → FILE</p>
                <h2>Xuất dữ liệu thành Excel hoặc CSV</h2>
                <p>Chọn nguồn SQL hoặc MongoDB để tải dữ liệu xuống.</p>
                </div>
            </div>
            <h3 class="helper-source-title">Nguồn SQL</h3>
            <form class="helper-form" method="post">
                <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
                <input type="hidden" name="action" value="export">
                <label>PDO DSN
                    <input name="dsn" type="text" placeholder="mysql:host=localhost;dbname=my_database;charset=utf8mb4" required>
                </label>
                <div class="helper-form-row">
                    <label>Tài khoản SQL
                        <input name="username" type="text" autocomplete="username">
                    </label>
                    <label>Mật khẩu
                        <input name="password" type="password" autocomplete="new-password">
                    </label>
                </div>
                <label>Câu truy vấn SELECT
                    <textarea name="query" rows="5" placeholder="SELECT * FROM products LIMIT 100" required></textarea>
                </label>
                <p class="helper-note">Dùng tài khoản SQL chỉ có quyền đọc. Tối đa 5.000 dòng mỗi lần xuất.</p>
                <div class="helper-form-actions">
                    <label class="helper-format-label">Định dạng
                        <select name="format">
                            <option value="xlsx">Excel (.xlsx)</option>
                            <option value="csv">CSV (.csv)</option>
                        </select>
                    </label>
                    <button class="management-button primary-button" type="submit"<?= $spreadsheetError !== '' ? ' disabled' : '' ?>>Tải tệp xuống</button>
                </div>
            </form>

            <div class="helper-source-divider"><span>Hoặc xuất từ MongoDB</span></div>
            <h3 class="helper-source-title">Nguồn MongoDB</h3>
            <p class="helper-note">Dùng kết nối ứng dụng tới database <code><?= escapeHtml(getenv('MONGODB_DATABASE') ?: 'bh_NgoHoangKhang') ?></code>. ObjectId và ngày tháng được chuyển thành văn bản.</p>
            <form class="helper-form" method="post">
                <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
                <input type="hidden" name="action" value="export_mongo">
                <label>Collection
                    <select name="mongo_export_collection">
                        <option value="hanghoa_NgoHoangKhang">Hàng hóa</option>
                        <option value="hoadon_NgoHoangKhang">Hóa đơn</option>
                        <option value="cthd_NgoHoangKhang">Chi tiết hóa đơn</option>
                    </select>
                </label>
                <div class="helper-form-actions">
                    <label class="helper-format-label">Định dạng
                        <select name="format">
                            <option value="xlsx">Excel (.xlsx)</option>
                            <option value="csv">CSV (.csv)</option>
                        </select>
                    </label>
                    <button class="management-button primary-button" type="submit"<?= $spreadsheetError !== '' ? ' disabled' : '' ?>>Xuất MongoDB</button>
                </div>
            </form>
        </section>

        <section class="helper-card">
            <div class="helper-card-heading">
                <span class="helper-step">02</span>
                <div>
                    <p class="helper-eyebrow">FILE → SQL</p>
                    <h2>Nhập Excel/CSV vào SQL</h2>
                    <p>Dòng đầu tiên là tên cột; tên cột phải khớp với bảng đích.</p>
                </div>
            </div>
            <form class="helper-form" method="post" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
                <input type="hidden" name="action" value="import_sql">
                <label>Tệp Excel hoặc CSV
                    <input name="spreadsheet" type="file" accept=".xlsx,.csv" required>
                </label>
                <label>PDO DSN
                    <input name="dsn" type="text" placeholder="mysql:host=localhost;dbname=my_database;charset=utf8mb4" required>
                </label>
                <div class="helper-form-row">
                    <label>Tài khoản SQL
                        <input name="username" type="text" autocomplete="username">
                    </label>
                    <label>Mật khẩu
                        <input name="password" type="password" autocomplete="new-password">
                    </label>
                </div>
                <label>Tên bảng đích
                    <input name="table" type="text" placeholder="products" pattern="[A-Za-z_][A-Za-z0-9_]*" required>
                </label>
                <p class="helper-note">Tối đa 10 MB, 5.000 dòng và 100 cột. Dữ liệu được nhập trong một transaction; lỗi sẽ hoàn tác toàn bộ.</p>
                <button class="management-button primary-button" type="submit"<?= $spreadsheetError !== '' ? ' disabled' : '' ?>>Nhập vào SQL</button>
            </form>
        </section>

        <section class="helper-card">
            <div class="helper-card-heading">
                <span class="helper-step">03</span>
                <div>
                    <p class="helper-eyebrow">FILE → NOSQL</p>
                    <h2>Nhập Excel/CSV vào MongoDB</h2>
                    <p>Mỗi dòng dữ liệu trở thành một document trong collection.</p>
                </div>
            </div>
            <form class="helper-form" method="post" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
                <input type="hidden" name="action" value="import_mongo">
                <label>Tệp Excel hoặc CSV
                    <input name="spreadsheet" type="file" accept=".xlsx,.csv" required>
                </label>
                <label>MongoDB URI
                    <input name="mongo_uri" type="password" autocomplete="new-password" placeholder="mongodb://localhost:27017" required>
                </label>
                <div class="helper-form-row">
                    <label>Database
                        <input name="mongo_database" type="text" placeholder="my_database" required>
                    </label>
                    <label>Collection
                        <input name="mongo_collection" type="text" placeholder="products" required>
                    </label>
                </div>
                <p class="helper-note">Tệp cần có hàng tiêu đề. Mỗi lần nhập thêm document mới, không ghi đè document hiện có.</p>
                <button class="management-button primary-button" type="submit"<?= $spreadsheetError !== '' ? ' disabled' : '' ?>>Nhập vào MongoDB</button>
            </form>
        </section>

        <section class="helper-card">
            <div class="helper-card-heading">
                <span class="helper-step">04</span>
                <div>
                    <p class="helper-eyebrow">JSON → MONGODB</p>
                    <h2>Nạp dữ liệu cửa hàng đã gửi</h2>
                    <p>Nạp các collection hàng hóa, hóa đơn và chi tiết hóa đơn vào database của ứng dụng.</p>
                </div>
            </div>
            <ul class="helper-json-files">
                <?php foreach ($providedJsonSources as $collectionName => $fileName): ?>
                    <li><code><?= escapeHtml($fileName) ?></code> → <code><?= escapeHtml($collectionName) ?></code></li>
                <?php endforeach; ?>
            </ul>
            <form class="helper-form" method="post">
                <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
                <input type="hidden" name="action" value="sync_json">
                <label class="helper-confirm-label">
                    <input name="confirm_json_import" type="checkbox" value="yes" required>
                    <span>Xác nhận nạp vào database <code><?= escapeHtml(getenv('MONGODB_DATABASE') ?: 'bh_NgoHoangKhang') ?></code>. Document cùng <code>_id</code> đã có sẽ được giữ nguyên.</span>
                </label>
                <button class="management-button primary-button" type="submit">Nạp 3 tệp JSON</button>
            </form>
        </section>
    </main>
</body>
</html>
