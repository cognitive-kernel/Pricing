<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Security;
use App\Core\View;
use App\Services\AuditService;
use App\Services\PermissionService;

final class PaymentAgreementPriorityController
{
    private function guard(): void
    {
        Auth::requireLogin();
        PermissionService::require(Auth::userId(), 'payment.agreement.priorities.manage');
    }

    public function index(): void
    {
        $this->guard();
        $rows = Database::connection()
            ->query('SELECT ID, PaymentAgreementName, Priority FROM dbo.PaymentAgreementPriorities ORDER BY Priority, ID')
            ->fetchAll();

        View::render('management/payment-agreement-priorities', compact('rows'));
    }

    public function store(): void
    {
        $this->guard();
        Security::verifyCsrf();

        $name = trim((string) ($_POST['payment_agreement_name'] ?? ''));
        $priority = filter_var($_POST['priority'] ?? null, FILTER_VALIDATE_INT);

        if ($name === '' || $priority === false || $priority === null || $priority < 1) {
            http_response_code(422);
            exit('نام توافق پرداخت و شماره اولویت معتبر الزامی است.');
        }

        $pdo = Database::connection();
        $check = $pdo->prepare('SELECT 1 FROM dbo.PaymentAgreementPriorities WHERE Priority = :priority');
        $check->execute(['priority' => $priority]);
        if ($check->fetchColumn() !== false) {
            http_response_code(409);
            exit('این شماره اولویت قبلاً ثبت شده است.');
        }

        $statement = $pdo->prepare('INSERT INTO dbo.PaymentAgreementPriorities(PaymentAgreementName, Priority) VALUES(:name, :priority)');
        $statement->execute(['name' => $name, 'priority' => $priority]);
        $id = (string) $pdo->lastInsertId();

        AuditService::log(Auth::userId(), 'payment_agreement_priority.create', 'payment_agreement_priority', $id, null, [
            'name' => $name,
            'priority' => $priority,
        ]);

        Security::redirect('/admin/payment-agreement-priorities');
    }

    public function update(int $id): void
    {
        $this->guard();
        Security::verifyCsrf();

        $name = trim((string) ($_POST['payment_agreement_name'] ?? ''));
        $priority = filter_var($_POST['priority'] ?? null, FILTER_VALIDATE_INT);

        if ($id < 1 || $name === '' || $priority === false || $priority === null || $priority < 1) {
            http_response_code(422);
            exit('نام توافق پرداخت و شماره اولویت معتبر الزامی است.');
        }

        $pdo = Database::connection();
        $check = $pdo->prepare('SELECT 1 FROM dbo.PaymentAgreementPriorities WHERE Priority = :priority AND ID <> :id');
        $check->execute(['priority' => $priority, 'id' => $id]);
        if ($check->fetchColumn() !== false) {
            http_response_code(409);
            exit('این شماره اولویت قبلاً برای توافق دیگری ثبت شده است.');
        }

        $beforeQuery = $pdo->prepare('SELECT PaymentAgreementName, Priority FROM dbo.PaymentAgreementPriorities WHERE ID = :id');
        $beforeQuery->execute(['id' => $id]);
        $before = $beforeQuery->fetch();
        if (!$before) {
            http_response_code(404);
            exit('توافق پرداخت یافت نشد.');
        }

        $statement = $pdo->prepare('UPDATE dbo.PaymentAgreementPriorities SET PaymentAgreementName = :name, Priority = :priority WHERE ID = :id');
        $statement->execute(['name' => $name, 'priority' => $priority, 'id' => $id]);

        AuditService::log(Auth::userId(), 'payment_agreement_priority.update', 'payment_agreement_priority', (string) $id, $before, [
            'name' => $name,
            'priority' => $priority,
        ]);

        Security::redirect('/admin/payment-agreement-priorities');
    }
}
