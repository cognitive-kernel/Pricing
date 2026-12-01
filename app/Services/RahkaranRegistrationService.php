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
        $configFile = BASE_PATH . '/config/rahkaran-registration.php';
        if (!is_file($configFile)) {
            throw new RuntimeException(
                'تنظیمات اتصال آزمایشی موجود نیست؛ فایل config/rahkaran-registration.php را ایجاد کنید.'
            );
        }

        $config = (array) require $configFile;
        $uid = trim((string) ($config['uid'] ?? ''));
        $pwd = (string) ($config['pwd'] ?? '');

        if ($uid === '' || $pwd === '') {
            throw new RuntimeException('نام کاربری و رمز عبور اتصال آزمایشی تنظیم نشده است.');
        }

        $dsn = 'sqlsrv:Server=192.168.1.110;Database=Rahkaran_sg3;TrustServerCertificate=1';

        try {
            $this->pdo = new PDO($dsn, $uid, $pwd, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } catch (PDOException $e) {
            error_log('Rahkaran TEST connection failed: ' . $e->getMessage());
            throw new RuntimeException('اتصال به دیتابیس آزمایشی راهکاران برقرار نشد.');
        }

        $identity = $this->pdo->query(
            "SELECT CONVERT(nvarchar(128), SERVERPROPERTY('ServerName')) AS ServerName,
                    DB_NAME() AS DatabaseName"
        )->fetch();

        $this->serverName = trim((string) ($identity['ServerName'] ?? ''));
        $this->databaseName = trim((string) ($identity['DatabaseName'] ?? ''));

        if ($this->serverName !== 'IT-Soleymani' || $this->databaseName !== 'Rahkaran_sg3') {
            throw new RuntimeException(
                'اتصال رد شد؛ مقصد واقعی با سرور IT-Soleymani و دیتابیس Rahkaran_sg3 مطابقت ندارد.'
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

        $in = implode(',', array_fill(0, count($wanted), '?'));
        $sql = 'SELECT p.ProductID, p.Number AS Code, p.Name,
                       p.UnitRef AS ProductUnitRef, u.Name AS UnitName
                FROM SLS3.Product AS p
                LEFT JOIN GNR3.Unit AS u ON u.UnitID = p.UnitRef
                WHERE p.Number IN (' . $in . ')';

        $statement = $this->pdo->prepare($sql);
        $statement->execute($wanted);

        $result = [];
        foreach ($statement->fetchAll() as $row) {
            $code = trim((string) ($row['Code'] ?? ''));
            if ($code !== '') {
                $result[$code] = $row;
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

        $in = implode(',', array_fill(0, count($wanted), '?'));
        $statement = $this->pdo->prepare(
            'SELECT PaymentAgreementID, Title
             FROM SLS3.PaymentAgreement
             WHERE PaymentAgreementID IN (' . $in . ')'
        );
        $statement->execute($wanted);

        $result = [];
        foreach ($statement->fetchAll() as $row) {
            $result[(int) $row['PaymentAgreementID']] = (string) $row['Title'];
        }

        return $result;
    }

    /**
     * Return product/date keys already present in Rahkaran.
     * The match is ProductCode + CreationDate rounded to the minute.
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
            if ($code === '' || strlen($date) < 16) {
                continue;
            }

            $minute = substr($date, 0, 16);
            $start = DateTimeImmutable::createFromFormat('Y-m-d H:i', $minute);
            if (!$start) {
                continue;
            }
            $end = $start->modify('+1 minute');

            $conditions[] = '(p.Number = ? AND pl.CreationDate >= ? AND pl.CreationDate < ?)';
            $params[] = $code;
            $params[] = $start->format('Y-m-d H:i:s');
            $params[] = $end->format('Y-m-d H:i:s');
        }

        if (!$conditions) {
            return [];
        }

        $sql = 'SELECT DISTINCT p.Number AS ProductCode,
                       CONVERT(varchar(16), pl.CreationDate, 120) AS CreationMinute
                FROM SLS3.PriceList AS pl
                INNER JOIN SLS3.PriceListItem AS pli ON pli.PriceListRef = pl.PriceListID
                INNER JOIN SLS3.Product AS p ON p.ProductID = pli.ProductRef
                WHERE ' . implode(' OR ', $conditions);

        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        $registered = [];
        foreach ($statement->fetchAll() as $row) {
            $key = trim((string) $row['ProductCode']) . '|' . trim((string) $row['CreationMinute']);
            $registered[$key] = true;
        }

        return $registered;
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

        return str_replace('T', ' ', substr($value, 0, 19));
    }
}
