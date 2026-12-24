<?php
declare(strict_types=1);

namespace App\Services;

use PDO;
use PDOException;
use RuntimeException;
use DateTimeImmutable;
use DateTimeInterface;

final class RahkaranRegistrationService
{
    private static ?self $instance = null;
    private PDO $pdo;
    private string $serverName;
    private string $databaseName;

    private function __construct()
    {
        $registrationConfig = BASE_PATH . '/config/rahkaran-registration.php';
        if (!is_file($registrationConfig)) {
            throw new RuntimeException(
                'فایل تنظیمات اتصال راهکاران پیدا نشد: config/rahkaran-registration.php'
            );
        }

        $registrationCredentials = (array) require $registrationConfig;
        $server = trim((string) ($registrationCredentials['server'] ?? ''));
        $database = trim((string) ($registrationCredentials['database'] ?? ''));
        $uid = trim((string) ($registrationCredentials['uid'] ?? ''));
        $pwd = (string) ($registrationCredentials['pwd'] ?? '');
        $trustServerCertificate = !empty($registrationCredentials['trust_server_certificate']);

        if ($server === '' || $database === '' || $uid === '' || $pwd === '') {
            throw new RuntimeException(
                'تنظیمات server، database، uid و pwd در config/rahkaran-registration.php کامل نیست.'
            );
        }

        $dsn = 'sqlsrv:Server=' . $server
            . ';Database=' . $database
            . ';TrustServerCertificate=' . ($trustServerCertificate ? '1' : '0');

        try {
            $this->pdo = new PDO($dsn, $uid, $pwd, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } catch (PDOException $e) {
            error_log('Rahkaran registration connection failed: ' . $e->getMessage());
            throw new RuntimeException('اتصال به سرور راهکاران برقرار نشد.');
        }

        $identity = $this->pdo->query(
            "SELECT CONVERT(nvarchar(128), SERVERPROPERTY('ServerName')) AS ServerName,
                    DB_NAME() AS DatabaseName"
        )->fetch();

        $this->serverName = trim((string) ($identity['ServerName'] ?? ''));
        $this->databaseName = trim((string) ($identity['DatabaseName'] ?? ''));

        if (strcasecmp($this->databaseName, $database) !== 0) {
            throw new RuntimeException(
                'اتصال رد شد؛ دیتابیس متصل‌شده با مقدار database در config/rahkaran-registration.php مطابقت ندارد.'
            );
        }
    }

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    public function connectionStatus(): array
    {
        return [
            'server' => $this->serverName,
            'database' => $this->databaseName,
        ];
    }

    public function productDetailsByCodes(array $codes): array
    {
        $wanted = array_values(array_unique(array_filter(array_map(
            static fn($code): string => trim((string) $code),
            $codes
        ), static fn(string $code): bool => $code !== '')));

        if (!$wanted) {
            return [];
        }

        $result = [];
        foreach (array_chunk($wanted, 1000) as $codeBatch) {
            $in = implode(',', array_fill(0, count($codeBatch), '?'));
            $sql = 'SELECT p.ProductID, p.Number AS Code, p.Name,
                           p.UnitRef AS ProductUnitRef, u.Name AS UnitName
                    FROM SLS3.Product AS p
                    LEFT JOIN GNR3.Unit AS u ON u.UnitID = p.UnitRef
                    WHERE p.Number IN (' . $in . ')';

            $statement = $this->pdo->prepare($sql);
            $statement->execute($codeBatch);

            foreach ($statement->fetchAll() as $row) {
                $code = trim((string) ($row['Code'] ?? ''));
                if ($code !== '') {
                    $result[$code] = $row;
                }
            }
        }

        return $result;
    }

    public function paymentAgreementTitlesByIds(array $ids): array
    {
        $wanted = array_values(array_unique(array_filter(array_map(
            static fn($id): int => (int) $id,
            $ids
        ), static fn(int $id): bool => $id > 0)));

        if (!$wanted) {
            return [];
        }

        $result = [];
        foreach (array_chunk($wanted, 1000) as $idBatch) {
            $in = implode(',', array_fill(0, count($idBatch), '?'));
            $statement = $this->pdo->prepare(
                'SELECT PaymentAgreementID, Title
                 FROM SLS3.PaymentAgreement
                 WHERE PaymentAgreementID IN (' . $in . ')'
            );
            $statement->execute($idBatch);

            foreach ($statement->fetchAll() as $row) {
                $result[(int) $row['PaymentAgreementID']] = (string) $row['Title'];
            }
        }

        return $result;
    }

    /**
     * Return product/date keys already present in Rahkaran.
     * The match is ProductCode + exact InquiryDate second.
     *
     * @param array<int, array{code:string,date:string}> $pairs
     * @return array<string, bool>
     */
    public function registeredProductDateKeys(array $pairs): array
    {
        $pairs = array_values($pairs);
        if (!$pairs) {
            return [];
        }

        $conditions = [];
        $params = [];
        foreach ($pairs as $pair) {
            $code = trim((string) ($pair['code'] ?? ''));
            $date = self::dateTimeString($pair['date'] ?? '');
            if ($code === '' || !self::isValidDateTimeString($date)) {
                continue;
            }

            $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date);
            if (!$start) {
                continue;
            }
            $end = $start->modify('+1 second');

            $conditions[] = '(p.Number = ? AND pl.CreationDate >= ? AND pl.CreationDate < ?)';
            $params[] = $code;
            $params[] = $start->format('Y-m-d H:i:s');
            $params[] = $end->format('Y-m-d H:i:s');
        }

        if (!$conditions) {
            return [];
        }

        $sql = 'SELECT DISTINCT p.Number AS ProductCode,
                       CONVERT(varchar(19), pl.CreationDate, 120) AS CreationSecond
                FROM SLS3.PriceList AS pl
                INNER JOIN SLS3.PriceListItem AS pli ON pli.PriceListRef = pl.PriceListID
                INNER JOIN SLS3.Product AS p ON p.ProductID = pli.ProductRef
                WHERE ' . implode(' OR ', $conditions);

        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        $registered = [];
        foreach ($statement->fetchAll() as $row) {
            $key = trim((string) $row['ProductCode']) . '|' . trim((string) $row['CreationSecond']);
            $registered[$key] = true;
        }

        return $registered;
    }

    /**
     * Return the latest registered PriceList creation date for each product.
     *
     * @param array<int, string> $codes
     * @return array<string, string> ProductCode => YYYY-MM-DD HH:MM:SS
     */
    public function latestRegisteredProductDatesByCodes(array $codes): array
    {
        $wanted = array_values(array_unique(array_filter(array_map(
            static fn($code): string => trim((string) $code),
            $codes
        ), static fn(string $code): bool => $code !== '')));

        if (!$wanted) {
            return [];
        }

        $in = implode(',', array_fill(0, count($wanted), '?'));
        $sql = 'SELECT p.Number AS ProductCode,
                       CONVERT(varchar(19), MAX(pl.CreationDate), 120) AS LatestCreationDate
                FROM SLS3.PriceList AS pl
                INNER JOIN SLS3.PriceListItem AS pli ON pli.PriceListRef = pl.PriceListID
                INNER JOIN SLS3.Product AS p ON p.ProductID = pli.ProductRef
                WHERE p.Number IN (' . $in . ')
                GROUP BY p.Number';

        $statement = $this->pdo->prepare($sql);
        $statement->execute($wanted);

        $latest = [];
        foreach ($statement->fetchAll() as $row) {
            $code = trim((string) ($row['ProductCode'] ?? ''));
            $date = trim((string) ($row['LatestCreationDate'] ?? ''));
            if ($code !== '' && self::isValidDateTimeString($date)) {
                $latest[$code] = $date;
            }
        }

        return $latest;
    }

    /**
     * Return registered product/date/payment-agreement keys.
     *
     * @param array<int, array{code:string,date:string,agreement_id:int}> $pairs
     * @return array<string, bool>
     */
    public function registeredProductAgreementKeys(array $pairs): array
    {
        $validPairs = [];
        foreach ($pairs as $pair) {
            $code = trim((string) ($pair['code'] ?? ''));
            $date = self::dateTimeString($pair['date'] ?? '');
            $agreementId = (int) ($pair['agreement_id'] ?? 0);
            if ($code === '' || !self::isValidDateTimeString($date) || $agreementId <= 0) {
                continue;
            }

            $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date);
            if (!$start) {
                continue;
            }

            $validPairs[] = [
                'code' => $code,
                'start' => $start->format('Y-m-d H:i:s'),
                'end' => $start->modify('+1 second')->format('Y-m-d H:i:s'),
                'agreement_id' => $agreementId,
            ];
        }

        if (!$validPairs) {
            return [];
        }

        $registered = [];
        // Four SQL parameters are used per pair; 500 pairs stay below SQL Server's 2100 limit.
        foreach (array_chunk($validPairs, 500) as $pairBatch) {
            $conditions = [];
            $params = [];
            foreach ($pairBatch as $pair) {
                $conditions[] = '(p.Number = ? AND pl.CreationDate >= ? AND pl.CreationDate < ? AND rr.PaymentAgreementRef = ?)';
                $params[] = $pair['code'];
                $params[] = $pair['start'];
                $params[] = $pair['end'];
                $params[] = $pair['agreement_id'];
            }

            $sql = 'SELECT DISTINCT p.Number AS ProductCode,
                           CONVERT(varchar(19), pl.CreationDate, 120) AS CreationSecond,
                           rr.PaymentAgreementRef
                    FROM SLS3.PriceList AS pl
                    INNER JOIN SLS3.PriceListItem AS pli ON pli.PriceListRef = pl.PriceListID
                    INNER JOIN SLS3.Product AS p ON p.ProductID = pli.ProductRef
                    INNER JOIN SLS3.PriceListResultRow AS rr ON rr.PriceListRef = pl.PriceListID
                    WHERE ' . implode(' OR ', $conditions);

            $statement = $this->pdo->prepare($sql);
            $statement->execute($params);

            foreach ($statement->fetchAll() as $row) {
                $key = trim((string) $row['ProductCode']) . '|'
                    . trim((string) $row['CreationSecond']) . '|'
                    . (int) $row['PaymentAgreementRef'];
                $registered[$key] = true;
            }
        }

        return $registered;
    }

    /**
     * Execute the tested V6 script for one PriceList header.
     * A header may contain multiple products and a shared set of payment agreements.
     * The V6 numbering, reservation, lock and transaction logic is kept in the SQL script.
     *
     * @param array<int, array{code:string,product_unit_ref:int,fee:float}> $items
     * @param array<int, int> $paymentAgreementIds Shared by every item in this header.
     */
    public function registerDraftGroup(
        array $items,
        array $paymentAgreementIds,
        string $inquiryDate,
        string $headerTitle
    ): array {
        if (!$items || count($items) > 1000) {
            throw new RuntimeException('تعداد کالاهای سربرگ خالی یا بیش از حد مجاز است.');
        }

        $normalizedItems = [];
        $seenItems = [];
        foreach (array_values($items) as $index => $item) {
            $productCode = trim((string)($item['code'] ?? ''));
            $productUnitRef = (int)($item['product_unit_ref'] ?? 0);
            $fee = (float)($item['fee'] ?? 0);

            if ($productCode === '' || strlen($productCode) > 100
                || $productUnitRef <= 0 || !is_finite($fee) || $fee <= 0) {
                throw new RuntimeException('ورودی یکی از کالاها، واحد یا مبلغ نهایی معتبر نیست.');
            }

            // Enforce whole-unit prices at the final registration boundary as well.
            $fee = ceil($fee);

            $itemKey = serialize([$productCode, $productUnitRef]);
            if (isset($seenItems[$itemKey])) {
                throw new RuntimeException('یک کالا/واحد بیش از یک بار در یک سربرگ انتخاب شده است.');
            }
            $seenItems[$itemKey] = true;

            $quotedCode = $this->pdo->quote($productCode);
            if (!is_string($quotedCode) || $quotedCode === '') {
                throw new RuntimeException('کد یکی از کالاها برای ساخت دستور ثبت معتبر نیست.');
            }

            $normalizedItems[] = [
                'line_no' => $index + 1,
                'code' => $productCode,
                'product_unit_ref' => $productUnitRef,
                'fee' => $fee,
                'quoted_code' => 'N' . $quotedCode,
                'fee_sql' => number_format($fee, 0, '.', ''),
            ];
        }

        $agreements = array_values(array_unique(array_filter(
            array_map(static fn($id): int => (int) $id, $paymentAgreementIds),
            static fn(int $id): bool => $id > 0
        )));
        sort($agreements);
        if (!$agreements) {
            throw new RuntimeException('هیچ توافق پرداخت معتبری برای سربرگ انتخاب نشده است.');
        }

        $date = self::dateTimeString($inquiryDate);
        if (!self::isValidDateTimeString($date)) {
            throw new RuntimeException(
                'تاریخ استعلام نامعتبر است. مقدار دریافتی: ' . ($date !== '' ? $date : '[خالی]')
            );
        }
        $dateObject = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date);
        if (!$dateObject) {
            throw new RuntimeException('تبدیل تاریخ استعلام به تاریخ میلادی ناموفق بود.');
        }
        $headerTitle = trim($headerTitle);
        $titleLength = function_exists('mb_strlen') ? mb_strlen($headerTitle, 'UTF-8') : strlen($headerTitle);
        if ($headerTitle === '' || $titleLength > 200) {
            throw new RuntimeException('عنوان سربرگ باید نام شرکت و زمان استعلام معتبر و حداکثر ۲۰۰ نویسه باشد.');
        }

        $sqlFile = BASE_PATH . '/database/queries/rahkaran_price_list_multi_item_autonumber_test_v6.sql';
        $sql = @file_get_contents($sqlFile);
        if (!is_string($sql) || $sql === '') {
            throw new RuntimeException('فایل SQL آزموده‌شده V6 در مخزن موجود نیست.');
        }

        $itemValues = [];
        foreach ($normalizedItems as $item) {
            $itemValues[] = '(' . $item['line_no'] . ','
                . $item['quoted_code'] . ','
                . $item['product_unit_ref'] . ','
                . $item['fee_sql'] . ')';
        }
        $itemInsert = 'INSERT INTO @Items([LineNo],ProductCode,ProductUnitRef,Fee) VALUES '
            . implode(',' . PHP_EOL . '    ', $itemValues) . ';';

        $agreementValues = implode(',', array_map(
            static fn(int $id): string => '(' . $id . ')',
            $agreements
        ));
        $agreementInsert = 'INSERT INTO @Agreements(PaymentAgreementRef) VALUES ' . $agreementValues . ';';

        $sql = preg_replace('/@CommitChanges bit = 0/', '@CommitChanges bit = 1', $sql, 1, $commitCount);
        $sql = preg_replace('/@AllowCommitOnTestClone bit = 0/', '@AllowCommitOnTestClone bit = 1', $sql, 1, $allowCount);
        $sql = preg_replace('/@EnforceSingleAgreement bit = 1/', '@EnforceSingleAgreement bit = 0', $sql, 1, $singleCount);
        $sql = preg_replace(
            "/@StartDate datetime = '2026-11-25T09:00:00'/",
            "@StartDate datetime = CONVERT(datetime, '" . $date . "', 120)",
            $sql,
            1,
            $dateCount
        );
        $quotedHeaderTitle = str_replace("'", "''", $headerTitle);
        $sql = preg_replace(
            "/@PriceListTitlePrefix nvarchar\\(200\\) = N'Pricing-AUTO-TEST-4ITEM-PA20'/",
            "@PriceListTitlePrefix nvarchar(200) = N'" . $quotedHeaderTitle . "'",
            $sql,
            1,
            $titleCount
        );
        $sql = preg_replace(
            '/INSERT INTO @Items\\(\\[LineNo\\],ProductCode,ProductUnitRef,Fee\\) VALUES\\s*.*?;\\s*/s',
            $itemInsert . PHP_EOL,
            $sql,
            1,
            $itemsCount
        );
        $sql = preg_replace(
            '/INSERT INTO @Agreements\\(PaymentAgreementRef\\) VALUES\\s*\\(20\\);/',
            $agreementInsert,
            $sql,
            1,
            $agreementsCount
        );

        // V6 formats this assignment across multiple lines. Match SQL whitespace
        // instead of relying on one exact line layout, then remove the number suffix.
        $sql = preg_replace(
            '/SET\s+@PriceListTitle\s*=\s*CONVERT\s*\(\s*nvarchar\s*\(\s*256\s*\)\s*,\s*CONCAT\s*\(\s*@PriceListTitlePrefix\s*,\s*N\'-\'\s*,\s*@PriceListNumber\s*\)\s*\)\s*;/i',
            'SET @PriceListTitle=CONVERT(nvarchar(256), @PriceListTitlePrefix);',
            $sql,
            1,
            $titleExpressionCount
        );

        if ($commitCount !== 1 || $allowCount !== 1 || $singleCount !== 1
            || $dateCount !== 1 || $titleCount !== 1 || $titleExpressionCount !== 1
            || $itemsCount !== 1 || $agreementsCount !== 1) {
            throw new RuntimeException('ساختار اسکریپت V6 با نسخه مورد انتظار مطابقت ندارد؛ ثبت متوقف شد.');
        }

        // Match the explicit duplicate rule: PriceList.CreationDate must be
        // the complete Pricing InquiryDate timestamp, including seconds.
        $sql = str_replace('SET @Now=GETDATE();', 'SET @Now=@StartDate;', $sql, $nowCount);
        if ($nowCount !== 1) {
            throw new RuntimeException('نگاشت CreationDate در اسکریپت V6 قابل اعمال نیست؛ ثبت متوقف شد.');
        }

        $reservationLockQuery = "SELECT @MaxOrdinaryReserved = MAX(ReservedSerial),
           @ReservationsBefore = COUNT_BIG(*)
    FROM SYS3.NumberingRangeReservation WITH (TABLOCKX,HOLDLOCK)
    WHERE NumberingMethodRangeRef=@NumberingRangeID AND DomainKey=@DomainKey
      AND ReservedSerial >= 1 AND ReservedSerial < @KnownTestMarker;";
        $duplicateGuard = $reservationLockQuery . "
    IF EXISTS (
        SELECT 1
        FROM SLS3.PriceList AS pl
        INNER JOIN SLS3.PriceListItem AS pli ON pli.PriceListRef=pl.PriceListID
        INNER JOIN SLS3.Product AS p ON p.ProductID=pli.ProductRef
        INNER JOIN SLS3.PriceListResultRow AS rr ON rr.PriceListRef=pl.PriceListID
        INNER JOIN @Items AS src ON src.ProductCode=p.Number
        INNER JOIN @Agreements AS requested ON requested.PaymentAgreementRef=rr.PaymentAgreementRef
        WHERE pl.CreationDate>=@StartDate
          AND pl.CreationDate<DATEADD(SECOND,1,@StartDate)
    )
        THROW 52053,'Product, InquiryDate second and PaymentAgreement already registered.',1;";
        $sql = str_replace($reservationLockQuery, $duplicateGuard, $sql, $guardCount);
        if ($guardCount !== 1) {
            throw new RuntimeException('محافظ ثبت تکراری در V6 اضافه نشد؛ ثبت متوقف شد.');
        }

        // Remove SQLCMD batch separators; PDO_SQLSRV executes the full T-SQL batch.
        $sql = preg_replace('/^\\s*GO\\s*$/mi', '', $sql);
        $statement = $this->pdo->query($sql);
        $summary = null;
        $executionResult = null;
        do {
            if ($statement->columnCount() > 0) {
                while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
                    if (array_key_exists('PriceListID', $row) && array_key_exists('PriceListNumber', $row)) {
                        $summary = $row;
                    }
                    if (array_key_exists('ExecutionResult', $row)) {
                        $executionResult = (string)$row['ExecutionResult'];
                    }
                }
            }
        } while ($statement->nextRowset());

        if (!is_array($summary) || (int) ($summary['State'] ?? 0) !== 1
            || (int) ($summary['RequestedCommitOnClone'] ?? 0) !== 1
            || !str_contains((string)$executionResult, 'COMMITTED ON TEST CLONE ONLY')) {
            throw new RuntimeException('خروجی ثبت V6 کامل نیست؛ نتیجه نهایی قابل تأیید نیست.');
        }

        return $summary;
    }

    public static function isValidDateTimeString(string $value): bool
    {
        if (!preg_match('/^(\\d{4})-(\\d{2})-(\\d{2}) (\\d{2}):(\\d{2}):(\\d{2})$/', $value, $parts)) {
            return false;
        }

        $year = (int) $parts[1];
        $month = (int) $parts[2];
        $day = (int) $parts[3];
        $hour = (int) $parts[4];
        $minute = (int) $parts[5];
        $second = (int) $parts[6];

        return checkdate($month, $day, $year)
            && $hour >= 0 && $hour <= 23
            && $minute >= 0 && $minute <= 59
            && $second >= 0 && $second <= 59;
    }

    public static function dateTimeString(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }

        // ProductPriceMonitor.InquiryDate may be a SQL DATE (without a time).
        // Normalize date-only values to midnight so registration uses one
        // consistent datetime representation instead of rejecting valid dates.
        if (preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $value)) {
            return $value . ' 00:00:00';
        }

        $normalized = str_replace('T', ' ', substr($value, 0, 19));
        if (preg_match('/^\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}$/', $normalized)) {
            return $normalized . ':00';
        }

        return $normalized;
    }
}
