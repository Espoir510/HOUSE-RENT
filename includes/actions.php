<?php
declare(strict_types=1);

function create_user_notifications(PDO $pdo, array $recipientIds, ?array $actor, string $title, string $body, string $type = 'system'): int
{
    $recipientIds = array_values(array_unique(array_filter(array_map('intval', $recipientIds), function ($id) {
        return $id > 0;
    })));
    if (!$recipientIds) {
        return 0;
    }

    $senderName = $actor ? trim((string) $actor['name']) : 'Haven & Key';
    $senderRole = $actor ? (string) $actor['role'] : 'system';
    $senderId = $actor && isset($actor['id']) ? (int) $actor['id'] : null;
    $insert = $pdo->prepare('INSERT INTO user_notifications (recipient_id, sender_user_id, sender_name, sender_role, notification_type, title, body) VALUES (?, ?, ?, ?, ?, ?, ?)');
    foreach ($recipientIds as $recipientId) {
        $insert->execute([$recipientId, $senderId, $senderName, $senderRole, $type, $title, $body]);
    }

    return count($recipientIds);
}

function active_user_ids_for_roles(PDO $pdo, array $roles): array
{
    $roles = array_values(array_unique(array_filter($roles, function ($role) {
        return in_array($role, ['super_admin', 'staff', 'landlord', 'tenant', 'applicant'], true);
    })));
    if (!$roles) {
        return [];
    }

    $placeholders = implode(', ', array_fill(0, count($roles), '?'));
    $query = $pdo->prepare("SELECT id FROM users WHERE status = 'active' AND role IN ($placeholders)");
    $query->execute($roles);
    return array_map('intval', $query->fetchAll(PDO::FETCH_COLUMN));
}

function linked_tenant_ids(PDO $pdo, int $landlordId): array
{
    $query = $pdo->prepare("SELECT DISTINCT tenant.id FROM leases l JOIN users tenant ON tenant.id = l.tenant_user_id AND tenant.role = 'tenant' AND tenant.status = 'active' WHERE l.landlord_user_id = ? AND l.status = 'active'");
    $query->execute([$landlordId]);
    return array_map('intval', $query->fetchAll(PDO::FETCH_COLUMN));
}

function send_notification_message(PDO $pdo, string $page, array $user): void
{
    if ($page !== 'notifications' || !in_array($user['role'], ['super_admin', 'staff', 'landlord'], true)) {
        throw new InvalidArgumentException('Send updates from your notifications page.');
    }

    $title = trim((string) ($_POST['title'] ?? ''));
    $body = trim((string) ($_POST['body'] ?? ''));
    $scope = (string) ($_POST['recipient_scope'] ?? '');
    if ($title === '' || strlen($title) > 180 || $body === '' || strlen($body) > 4000) {
        throw new InvalidArgumentException('Enter a title (up to 180 characters) and message (up to 4,000 characters).');
    }

    $isLandlord = $user['role'] === 'landlord';
    if ($isLandlord) {
        $allowedRecipients = linked_tenant_ids($pdo, (int) $user['id']);
        if (!in_array($scope, ['all', 'selected'], true)) {
            throw new InvalidArgumentException('Landlords can message all tenants linked to their active leases or choose specific linked tenants.');
        }
        if ($scope === 'all') {
            $recipients = $allowedRecipients;
        } else {
            $selectedIds = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['recipient_ids'] ?? [])), function ($id) {
                return $id > 0;
            })));
            if (!$selectedIds || array_diff($selectedIds, $allowedRecipients)) {
                throw new InvalidArgumentException('Choose only tenants linked to your active leases.');
            }
            $recipients = $selectedIds;
        }
    } elseif ($scope === 'all') {
        $recipients = active_user_ids_for_roles($pdo, ['super_admin', 'staff', 'landlord', 'tenant', 'applicant']);
    } elseif ($scope === 'role') {
        $role = (string) ($_POST['recipient_role'] ?? '');
        if (!in_array($role, ['super_admin', 'staff', 'landlord', 'tenant', 'applicant'], true)) {
            throw new InvalidArgumentException('Choose a valid user role to receive this update.');
        }
        $recipients = active_user_ids_for_roles($pdo, [$role]);
    } elseif ($scope === 'selected') {
        $selectedIds = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['recipient_ids'] ?? [])), function ($id) {
            return $id > 0;
        })));
        if (!$selectedIds) {
            throw new InvalidArgumentException('Select at least one recipient.');
        }
        $placeholders = implode(', ', array_fill(0, count($selectedIds), '?'));
        $query = $pdo->prepare("SELECT id FROM users WHERE status = 'active' AND id IN ($placeholders)");
        $query->execute($selectedIds);
        $recipients = array_map('intval', $query->fetchAll(PDO::FETCH_COLUMN));
        if (array_diff($selectedIds, $recipients)) {
            throw new InvalidArgumentException('Choose only active user accounts.');
        }
    } else {
        throw new InvalidArgumentException('Choose who should receive this update.');
    }

    $recipients = array_values(array_diff(array_unique($recipients), [(int) $user['id']]));
    if (!$recipients) {
        throw new InvalidArgumentException('There are no eligible recipients for this update.');
    }

    $pdo->beginTransaction();
    try {
        $count = create_user_notifications($pdo, $recipients, $user, $title, $body, 'announcement');
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    flash('Update sent to ' . $count . ' user' . ($count === 1 ? '' : 's') . '.');
    redirect(page_url('notifications'));
}

function handle_post(PDO $pdo, string $page, ?array $user): void
{
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'setup_admin' || ($action === 'register_account' && ($_POST['role'] ?? '') === 'admin')) {
        $registrationPage = $action === 'setup_admin' ? 'setup' : 'register';
        if ($page !== $registrationPage) {
            throw new InvalidArgumentException('Use the correct account registration page.');
        }
        $count = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'super_admin'")->fetchColumn();
        if ($count !== 0) {
            flash('Admin registration is closed. Ask an existing Super Admin to create an account.', 'error');
            redirect(page_url($registrationPage));
        }
        $name = trim((string) ($_POST['name'] ?? ''));
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 12) {
            flash('Enter your name, a valid email, and a password of at least 12 characters.', 'error');
            redirect(page_url($registrationPage));
        }
        $statement = $pdo->prepare("INSERT INTO users (name, email, password_hash, role, status) VALUES (?, ?, ?, 'super_admin', 'active')");
        $statement->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT)]);
        flash('Super Admin created. Sign in to continue.');
        redirect(page_url('login'));
    }

    if ($action === 'login') {
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');
        $requestedRole = (string) ($_POST['role'] ?? '');
        $roleGroups = [
            'admin' => ['super_admin', 'staff'],
            'landlord' => ['landlord'],
            'tenant' => ['tenant'],
        ];
        $ipHash = hash('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
        $attempts = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip_hash = ? AND attempted_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)');
        $attempts->execute([$ipHash]);
        if ((int) $attempts->fetchColumn() >= 10) {
            flash('Too many sign-in attempts. Wait 15 minutes and try again.', 'error');
            redirect(page_url('login'));
        }
        $statement = $pdo->prepare("SELECT id, password_hash, role FROM users WHERE email = ? AND status = 'active' AND password_hash IS NOT NULL LIMIT 1");
        $statement->execute([$email]);
        $account = $statement->fetch();
        $roleMatches = $requestedRole === '' || (isset($roleGroups[$requestedRole]) && $account && in_array($account['role'], $roleGroups[$requestedRole], true));
        if (!$account || !$roleMatches || !password_verify($password, $account['password_hash'])) {
            $recordAttempt = $pdo->prepare('INSERT INTO login_attempts (ip_hash, attempted_at) VALUES (?, NOW())');
            $recordAttempt->execute([$ipHash]);
            flash('The email, password, or account type is incorrect.', 'error');
            redirect(page_url('login'));
        }
        $clearAttempts = $pdo->prepare('DELETE FROM login_attempts WHERE ip_hash = ?');
        $clearAttempts->execute([$ipHash]);
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $account['id'];
        unset($_SESSION['csrf_token']);
        flash('You are signed in.');
        redirect(page_url(in_array($account['role'], ['super_admin', 'staff'], true) ? 'admin' : ($account['role'] === 'landlord' ? 'landlord' : 'tenant-payments')));
    }

    if ($action === 'register_account') {
        if ($page !== 'register') {
            throw new InvalidArgumentException('Use the registration page to create an account.');
        }
        $name = trim((string) ($_POST['name'] ?? ''));
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');
        $role = (string) ($_POST['role'] ?? '');
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 12 || !in_array($role, ['landlord', 'tenant'], true)) {
            flash('Enter valid account details, choose a role, and use a password of at least 12 characters.', 'error');
            redirect(page_url('register'));
        }
        $status = $role === 'landlord' ? 'pending' : 'active';
        $insert = $pdo->prepare('INSERT INTO users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?)');
        $insert->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT), $role, $status]);
        if ($role === 'landlord') {
            $landlordId = (int) $pdo->lastInsertId();
            create_user_notifications(
                $pdo,
                active_user_ids_for_roles($pdo, ['super_admin', 'staff']),
                ['id' => $landlordId, 'name' => $name, 'role' => 'landlord'],
                'Landlord registration pending',
                $name . ' registered as a landlord and is awaiting account approval.'
            );
            flash('Landlord registration received. You can sign in after a Super Admin approves your account.');
            redirect(page_url('login'));
        }
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $pdo->lastInsertId();
        unset($_SESSION['csrf_token']);
        flash('Tenant account created.');
        redirect(page_url('tenant-payments'));
    }

    if ($action === 'register_tenant') {
        $name = trim((string) ($_POST['name'] ?? ''));
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 12) {
            flash('Enter your name, a valid email, and a password of at least 12 characters.', 'error');
            redirect(page_url('register'));
        }
        $insert = $pdo->prepare("INSERT INTO users (name, email, password_hash, role, status) VALUES (?, ?, ?, 'tenant', 'active')");
        $insert->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT)]);
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $pdo->lastInsertId();
        unset($_SESSION['csrf_token']);
        flash('Tenant account created.');
        redirect(page_url('tenant-payments'));
    }

    if ($action === 'logout') {
        $_SESSION = [];
        session_regenerate_id(true);
        flash('You are signed out.');
        redirect(page_url('login'));
    }

    if ($action === 'submit_rent_payment') {
        require_roles($user, ['tenant']);
        if ($page !== 'tenant-payments') {
            throw new InvalidArgumentException('Submit rent payments from your tenant portal.');
        }
        $leaseId = (int) ($_POST['lease_id'] ?? 0);
        $amount = filter_var($_POST['amount'] ?? null, FILTER_VALIDATE_FLOAT);
        $method = (string) ($_POST['payment_method'] ?? '');
        $reference = trim((string) ($_POST['payment_reference'] ?? ''));
        $currentPeriod = date('Y-m-01');
        if ($leaseId < 1 || $amount === false || $amount <= 0 || round($amount, 2) !== (float) $amount || !in_array($method, ['mpesa', 'bank_transfer'], true) || strlen($reference) < 3 || strlen($reference) > 100) {
            flash('Enter a valid payment amount, payment method, and transaction reference.', 'error');
            redirect(page_url('tenant-payments'));
        }
        $pdo->beginTransaction();
        try {
            $leaseQuery = $pdo->prepare("SELECT l.id, l.monthly_rent, l.rent_currency, l.start_date, p.title FROM leases l JOIN properties p ON p.id = l.property_id WHERE l.id = ? AND l.tenant_user_id = ? AND l.status = 'active' FOR UPDATE");
            $leaseQuery->execute([$leaseId, (int) $user['id']]);
            $lease = $leaseQuery->fetch();
            if (!$lease || ($lease['start_date'] && date('Y-m-01', strtotime($lease['start_date'])) > $currentPeriod)) {
                throw new InvalidArgumentException('Choose an active lease linked to your tenant account.');
            }
            $contractQuery = $pdo->prepare('SELECT id FROM lease_contracts WHERE lease_id = ?');
            $contractQuery->execute([$leaseId]);
            if (!$contractQuery->fetchColumn()) {
                throw new InvalidArgumentException('Your landlord must upload the tenancy contract before you can submit rent references.');
            }
            $referenceQuery = $pdo->prepare('SELECT id FROM tenant_rent_payments WHERE payment_reference = ? LIMIT 1');
            $referenceQuery->execute([$reference]);
            if ($referenceQuery->fetchColumn()) {
                throw new InvalidArgumentException('That transaction reference has already been submitted.');
            }
            $submittedPayments = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM tenant_rent_payments WHERE lease_id = ? AND tenant_user_id = ? AND payment_period = ? AND status IN ('pending', 'confirmed')");
            $submittedPayments->execute([$leaseId, (int) $user['id'], $currentPeriod]);
            $balance = max(0, (float) $lease['monthly_rent'] - (float) $submittedPayments->fetchColumn());
            if ((float) $amount > $balance) {
                throw new InvalidArgumentException('The submitted amount cannot exceed the remaining rent balance for this month.');
            }
            $insert = $pdo->prepare("INSERT INTO tenant_rent_payments (lease_id, tenant_user_id, payment_period, amount, currency_code, payment_method, payment_reference) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $insert->execute([$leaseId, (int) $user['id'], $currentPeriod, $amount, $lease['rent_currency'], $method, $reference]);
            create_user_notifications(
                $pdo,
                active_user_ids_for_roles($pdo, ['super_admin', 'staff']),
                $user,
                'Tenant payment needs review',
                $user['name'] . ' submitted a rent payment reference for ' . $lease['title'] . '.'
            );
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
        flash('Payment reference submitted. Your balance will update after staff verifies the transaction.');
        redirect(page_url('tenant-payments'));
    }

    if ($action === 'submit_application') {
        $propertyId = (int) ($_POST['property_id'] ?? 0);
        $property = $pdo->prepare("SELECT id, title FROM properties WHERE id = ? AND status = 'available'");
        $property->execute([$propertyId]);
        $name = trim((string) ($_POST['first_name'] ?? ''));
        $surname = trim((string) ($_POST['last_name'] ?? ''));
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $phone = trim((string) ($_POST['phone'] ?? ''));
        $propertyData = $property->fetch();
        $employmentChoice = trim((string) ($_POST['employment_status'] ?? ''));
        $employmentStatus = $employmentChoice === 'other'
            ? trim((string) ($_POST['employment_status_details'] ?? ''))
            : $employmentChoice;
        $knownEmploymentStatuses = ['Employed', 'Self-employed', 'Other income'];
        $customEmploymentStatuses = rental_custom_options($pdo, 'employment_status');
        $incomeSourceChoice = trim((string) ($_POST['income_source'] ?? ''));
        $incomeSource = $incomeSourceChoice === 'other'
            ? trim((string) ($_POST['income_source_details'] ?? ''))
            : $incomeSourceChoice;
        $knownIncomeSources = ['Salary / wages', 'Self-employment', 'Business income', 'Rental income', 'Pension / retirement', 'Investments', 'Family support', 'Government assistance'];
        $customIncomeSources = rental_custom_options($pdo, 'income_source');
        if ($employmentChoice === 'other') {
            if ($employmentStatus === '' || strlen($employmentStatus) > 60) {
                throw new InvalidArgumentException('Enter an employment status between 1 and 60 characters.');
            }
        } elseif (!in_array($employmentChoice, $knownEmploymentStatuses, true) && !in_array($employmentChoice, $customEmploymentStatuses, true)) {
            throw new InvalidArgumentException('Choose a valid employment status.');
        }
        if ($incomeSourceChoice === 'other') {
            if ($incomeSource === '' || strlen($incomeSource) > 80) {
                throw new InvalidArgumentException('Enter an income source between 1 and 80 characters.');
            }
        } elseif (!in_array($incomeSourceChoice, $knownIncomeSources, true) && !in_array($incomeSourceChoice, $customIncomeSources, true)) {
            throw new InvalidArgumentException('Choose a valid source of income.');
        }
        if (!$propertyData || $name === '' || $surname === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || $phone === '') {
            flash('Please check your application details and try again.', 'error');
            redirect(page_url('application', ['id' => $propertyId]));
        }
        $idDocument = null;
        $incomeDocument = null;
        try {
            $idDocument = store_upload('id_document', true, true);
            $incomeDocument = store_upload('income_document', false, true);
            $pdo->beginTransaction();
            $availableProperty = $pdo->prepare("SELECT id, title FROM properties WHERE id = ? AND status = 'available' FOR UPDATE");
            $availableProperty->execute([$propertyId]);
            $propertyData = $availableProperty->fetch();
            if (!$propertyData) {
                throw new InvalidArgumentException('This home is no longer available for applications.');
            }
            $findUser = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
            $findUser->execute([$email]);
            $userId = $findUser->fetchColumn();
            if (!$userId) {
                $createUser = $pdo->prepare("INSERT INTO users (name, email, role, status) VALUES (?, ?, 'applicant', 'pending')");
                $createUser->execute([$name . ' ' . $surname, $email]);
                $userId = (int) $pdo->lastInsertId();
            }
            if ($employmentChoice === 'other') {
                $employmentStatus = save_rental_custom_option($pdo, 'employment_status', $employmentStatus, $user ? (int) $user['id'] : null);
            }
            if ($incomeSourceChoice === 'other') {
                $incomeSource = save_rental_custom_option($pdo, 'income_source', $incomeSource, $user ? (int) $user['id'] : null);
            }
            $insert = $pdo->prepare('INSERT INTO rental_applications (property_id, user_id, first_name, last_name, email, phone, employment_status, income_source, employer, monthly_income, current_address, rental_duration, previous_landlord, previous_landlord_contact) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $insert->execute([
                $propertyId,
                $userId,
                $name,
                $surname,
                $email,
                $phone,
                $employmentStatus,
                $incomeSource,
                trim((string) ($_POST['employer'] ?? '')),
                is_numeric($_POST['monthly_income'] ?? null) ? $_POST['monthly_income'] : null,
                trim((string) ($_POST['current_address'] ?? '')),
                trim((string) ($_POST['rental_duration'] ?? '')),
                trim((string) ($_POST['previous_landlord'] ?? '')),
                trim((string) ($_POST['previous_landlord_contact'] ?? '')),
            ]);
            $applicationId = (int) $pdo->lastInsertId();
            foreach (array_filter([$idDocument, $incomeDocument]) as $document) {
                $saveDocument = $pdo->prepare('INSERT INTO application_documents (application_id, document_type, storage_path, original_name, mime_type, file_size) VALUES (?, ?, ?, ?, ?, ?)');
                $documentType = $document === $idDocument ? 'identification' : 'income';
                $saveDocument->execute([$applicationId, $documentType, $document['path'], $document['original_name'], $document['mime'], $document['size']]);
            }
            create_user_notifications(
                $pdo,
                active_user_ids_for_roles($pdo, ['super_admin', 'staff']),
                $user ?: ['name' => $name . ' ' . $surname, 'role' => 'applicant'],
                'New rental application',
                $name . ' ' . $surname . ' applied for ' . $propertyData['title'] . '.'
            );
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            discard_upload($idDocument);
            discard_upload($incomeDocument);
            throw $exception;
        }
        flash('Application received. Our team will be in touch.');
        redirect(page_url('application', ['submitted' => 1]));
    }

    if (in_array($action, ['landlord_lead', 'contact_message', 'property_enquiry'], true)) {
        $name = trim((string) ($_POST['name'] ?? ''));
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            flash('Enter your name and a valid email address.', 'error');
            redirect(page_url($page));
        }
        $insert = $pdo->prepare('INSERT INTO inquiries (inquiry_type, name, email, phone, property_address, property_type, bedrooms, message) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $type = $action === 'landlord_lead' ? 'landlord' : ($action === 'property_enquiry' ? 'property' : 'general');
        $propertyAddress = trim((string) ($_POST['property_address'] ?? ''));
        $propertyType = trim((string) ($_POST['property_type'] ?? ''));
        $bedrooms = is_numeric($_POST['bedrooms'] ?? null) ? (int) $_POST['bedrooms'] : null;
        $propertyTypeChoice = $propertyType;
        if ($action === 'landlord_lead') {
            $propertyType = $propertyTypeChoice === 'other'
                ? trim((string) ($_POST['property_type_details'] ?? ''))
                : $propertyTypeChoice;
            $knownTypes = ['house', 'apartment', 'townhouse', 'studio'];
            $customTypes = rental_custom_options($pdo, 'property_type');
            if ($propertyTypeChoice === 'other') {
                if ($propertyType === '' || strlen($propertyType) > 80) {
                    throw new InvalidArgumentException('Enter a property type between 1 and 80 characters.');
                }
            } elseif (!in_array($propertyTypeChoice, $knownTypes, true) && !in_array($propertyTypeChoice, $customTypes, true)) {
                throw new InvalidArgumentException('Choose a valid property type.');
            }
        }
        if ($action === 'property_enquiry') {
            $propertyQuery = $pdo->prepare("SELECT address, property_type, bedrooms FROM properties WHERE id = ? AND status = 'available'");
            $propertyQuery->execute([(int) ($_POST['property_id'] ?? 0)]);
            $propertyData = $propertyQuery->fetch();
            if (!$propertyData) {
                throw new InvalidArgumentException('This property is no longer available.');
            }
            $propertyAddress = $propertyData['address'];
            $propertyType = $propertyData['property_type'];
            $bedrooms = (int) $propertyData['bedrooms'];
        }
        if ($action === 'landlord_lead' && $propertyTypeChoice === 'other') {
            $pdo->beginTransaction();
            try {
                $propertyType = save_rental_custom_option($pdo, 'property_type', $propertyType);
                $insert->execute([$type, $name, $email, trim((string) ($_POST['phone'] ?? '')), $propertyAddress, $propertyType, $bedrooms, trim((string) ($_POST['message'] ?? ''))]);
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $exception;
            }
        } else {
            $insert->execute([
                $type,
                $name,
                $email,
                trim((string) ($_POST['phone'] ?? '')),
                $propertyAddress,
                $propertyType,
                $bedrooms,
                trim((string) ($_POST['message'] ?? '')),
            ]);
        }
        flash('Thanks. Your message has been recorded and our team will follow up.');
        redirect(page_url($page, $action === 'property_enquiry' ? ['id' => (int) ($_POST['property_id'] ?? 0)] : []));
    }

    if ($action === 'maintenance_request') {
        require_roles($user, ['tenant']);
        if ($page !== 'support') {
            throw new InvalidArgumentException('Submit maintenance requests from tenant support.');
        }
        $name = trim((string) $user['name']);
        $email = strtolower(trim((string) $user['email']));
        $description = trim((string) ($_POST['description'] ?? ''));
        $leaseId = (int) ($_POST['lease_id'] ?? 0);
        if ($name === '' || $description === '' || $leaseId < 1) {
            throw new InvalidArgumentException('Choose an active rental and describe the maintenance issue.');
        }
        $leaseQuery = $pdo->prepare("SELECT l.property_id, l.landlord_user_id, p.address, p.title FROM leases l JOIN properties p ON p.id = l.property_id JOIN users landlord ON landlord.id = l.landlord_user_id AND landlord.role = 'landlord' AND landlord.status = 'active' WHERE l.id = ? AND l.tenant_user_id = ? AND l.status = 'active'");
        $leaseQuery->execute([$leaseId, (int) $user['id']]);
        $lease = $leaseQuery->fetch();
        if (!$lease) {
            throw new InvalidArgumentException('Choose an active rental linked to your account and an active landlord.');
        }
        $photo = store_upload('photo', false, true, true);
        try {
            $pdo->beginTransaction();
            $insert = $pdo->prepare('INSERT INTO maintenance_requests (property_id, tenant_user_id, assigned_landlord_id, submitted_name, submitted_email, property_address, category, urgency, description, photo_path) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $insert->execute([
                (int) $lease['property_id'],
                (int) $user['id'],
                (int) $lease['landlord_user_id'],
                $name,
                $email,
                (string) $lease['address'],
                trim((string) ($_POST['category'] ?? 'Other')),
                in_array($_POST['urgency'] ?? '', ['routine', 'urgent', 'emergency'], true) ? $_POST['urgency'] : 'routine',
                $description,
                $photo['path'] ?? null,
            ]);
            create_user_notifications(
                $pdo,
                [(int) $lease['landlord_user_id']],
                $user,
                'New maintenance request',
                $name . ' submitted a maintenance request for ' . $lease['title'] . '.'
            );
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            discard_upload($photo);
            throw $exception;
        }
        flash('Maintenance request sent to your landlord.');
        redirect(page_url('support'));
    }

    if (!$user) {
        redirect(page_url('login'));
    }

    switch ($action) {
        case 'send_notification':
            send_notification_message($pdo, $page, $user);
            return;
        case 'mark_notification_read':
            require_roles($user, ['super_admin', 'staff', 'landlord', 'tenant']);
            if ($page !== 'notifications') {
                throw new InvalidArgumentException('Update notifications from your inbox.');
            }
            $markRead = $pdo->prepare('UPDATE user_notifications SET read_at = NOW() WHERE id = ? AND recipient_id = ? AND read_at IS NULL');
            $markRead->execute([(int) ($_POST['id'] ?? 0), (int) $user['id']]);
            flash('Notification marked as read.');
            redirect(page_url('notifications'));
        case 'mark_all_notifications_read':
            require_roles($user, ['super_admin', 'staff', 'landlord', 'tenant']);
            if ($page !== 'notifications') {
                throw new InvalidArgumentException('Update notifications from your inbox.');
            }
            $markRead = $pdo->prepare('UPDATE user_notifications SET read_at = NOW() WHERE recipient_id = ? AND read_at IS NULL');
            $markRead->execute([(int) $user['id']]);
            flash('All notifications marked as read.');
            redirect(page_url('notifications'));
        case 'save_property':
            require_roles($user, ['landlord', 'staff', 'super_admin']);
            save_property($pdo, $user);
            return;
        case 'delete_property':
            require_roles($user, ['landlord']);
            delete_landlord_property($pdo, $user);
            return;
        case 'upload_lease_contract':
            require_roles($user, ['landlord']);
            upload_lease_contract($pdo, $user);
            return;
        case 'upload_property_photos':
            require_roles($user, ['landlord']);
            upload_property_photos($pdo, $user);
            return;
        case 'upload_property_contract_template':
            require_roles($user, ['landlord']);
            upload_property_contract_template($pdo, $user);
            return;
        case 'create_lease':
            require_roles($user, ['staff', 'super_admin']);
            if ($page !== 'operations') {
                throw new InvalidArgumentException('Create tenancies from Operations.');
            }
            $tenantId = (int) ($_POST['tenant_user_id'] ?? 0);
            $propertyId = (int) ($_POST['property_id'] ?? 0);
            $startDate = trim((string) ($_POST['start_date'] ?? ''));
            $parsedStartDate = DateTime::createFromFormat('!Y-m-d', $startDate);
            if ($tenantId < 1 || $propertyId < 1 || !$parsedStartDate || $parsedStartDate->format('Y-m-d') !== $startDate || $startDate > date('Y-m-d')) {
                throw new InvalidArgumentException('Choose an active tenant, an available or reserved property, and a valid start date that is not in the future.');
            }
            $tenantQuery = $pdo->prepare("SELECT id FROM users WHERE id = ? AND role = 'tenant' AND status = 'active'");
            $tenantQuery->execute([$tenantId]);
            if (!$tenantQuery->fetchColumn()) {
                throw new InvalidArgumentException('Choose an active tenant account.');
            }
            $pdo->beginTransaction();
            try {
                $propertyQuery = $pdo->prepare("SELECT id, owner_id, title, monthly_rent, currency_code FROM properties WHERE id = ? AND status IN ('available', 'reserved') FOR UPDATE");
                $propertyQuery->execute([$propertyId]);
                $property = $propertyQuery->fetch();
                if (!$property || (int) $property['owner_id'] < 1) {
                    throw new InvalidArgumentException('Choose a property that is still available or reserved and assigned to a landlord.');
                }
                $lease = $pdo->prepare("INSERT INTO leases (property_id, tenant_user_id, landlord_user_id, monthly_rent, rent_currency, start_date, status) VALUES (?, ?, ?, ?, ?, ?, 'active')");
                $lease->execute([$propertyId, $tenantId, (int) $property['owner_id'], $property['monthly_rent'], $property['currency_code'], $startDate]);
                $leaseId = (int) $pdo->lastInsertId();
                $templateQuery = $pdo->prepare('SELECT uploaded_by, storage_path, original_name, mime_type, file_size FROM property_contracts WHERE property_id = ?');
                $templateQuery->execute([$propertyId]);
                $template = $templateQuery->fetch();
                if ($template) {
                    $copyContract = $pdo->prepare('INSERT INTO lease_contracts (lease_id, uploaded_by, storage_path, original_name, mime_type, file_size) VALUES (?, ?, ?, ?, ?, ?)');
                    $copyContract->execute([$leaseId, $template['uploaded_by'], $template['storage_path'], $template['original_name'], $template['mime_type'], $template['file_size']]);
                }
                $updateProperty = $pdo->prepare("UPDATE properties SET status = 'rented' WHERE id = ? AND status IN ('available', 'reserved')");
                $updateProperty->execute([$propertyId]);
                if ($updateProperty->rowCount() !== 1) {
                    throw new InvalidArgumentException('This property is no longer available.');
                }
                create_user_notifications(
                    $pdo,
                    [$tenantId, (int) $property['owner_id']],
                    $user,
                    'New tenancy created',
                    'An active tenancy for ' . $property['title'] . ' started on ' . $startDate . ($template ? '. The property contract is available in your portal.' : '. The landlord should upload the property contract before rent references can be submitted.')
                );
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $exception;
            }
            flash($template ? 'Active tenancy created with its property contract.' : 'Active tenancy created. Rent references become available after the landlord uploads the contract.');
            redirect(page_url('operations', ['tab' => 'payments']));
        case 'review_tenant_payment':
            require_roles($user, ['staff', 'super_admin']);
            if ($page !== 'operations') {
                throw new InvalidArgumentException('Review tenant payments in Operations.');
            }
            $paymentId = (int) ($_POST['id'] ?? 0);
            $status = (string) ($_POST['status'] ?? '');
            $note = trim((string) ($_POST['review_note'] ?? ''));
            if ($paymentId < 1 || !in_array($status, ['confirmed', 'rejected'], true) || ($status === 'rejected' && $note === '')) {
                throw new InvalidArgumentException('Choose a valid payment decision and provide a reason when rejecting a submission.');
            }
            $pdo->beginTransaction();
            try {
                $paymentQuery = $pdo->prepare("SELECT tp.tenant_user_id, p.title FROM tenant_rent_payments tp JOIN leases l ON l.id = tp.lease_id JOIN properties p ON p.id = l.property_id WHERE tp.id = ? AND tp.status = 'pending' FOR UPDATE");
                $paymentQuery->execute([$paymentId]);
                $payment = $paymentQuery->fetch();
                if (!$payment) {
                    throw new InvalidArgumentException('This payment has already been reviewed or no longer exists.');
                }
                $review = $pdo->prepare("UPDATE tenant_rent_payments SET status = ?, review_note = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ? AND status = 'pending'");
                $review->execute([$status, $note, (int) $user['id'], $paymentId]);
                create_user_notifications(
                    $pdo,
                    [(int) $payment['tenant_user_id']],
                    $user,
                    $status === 'confirmed' ? 'Rent payment confirmed' : 'Rent payment needs attention',
                    $status === 'confirmed' ? 'Your rent payment for ' . $payment['title'] . ' was confirmed.' : 'Your rent payment for ' . $payment['title'] . ' was rejected. Reason: ' . $note
                );
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $exception;
            }
            flash($status === 'confirmed' ? 'Tenant payment confirmed.' : 'Tenant payment rejected with a reason.');
            redirect(page_url('operations', ['tab' => 'payments']));
        case 'review_application':
            $isLandlord = $user['role'] === 'landlord';
            if ($isLandlord) {
                if ($page !== 'landlord') {
                    throw new InvalidArgumentException('Review your property applications from the landlord workspace.');
                }
            } else {
                require_roles($user, ['staff', 'super_admin']);
                if ($page !== 'operations') {
                    throw new InvalidArgumentException('Review rental applications from Operations.');
                }
            }
            $status = (string) ($_POST['status'] ?? '');
            if (!in_array($status, ['in_review', 'approved', 'declined'], true)) {
                throw new InvalidArgumentException('Choose a valid application status.');
            }
            $applicationId = (int) ($_POST['id'] ?? 0);
            $pdo->beginTransaction();
            try {
                $reviewableStatuses = !$isLandlord && $status === 'declined'
                    ? "a.status IN ('pending', 'in_review', 'approved')"
                    : "a.status IN ('pending', 'in_review')";
                $ownershipFilter = $isLandlord ? ' AND p.owner_id = ?' : '';
                $applicationQuery = $pdo->prepare("SELECT a.user_id, a.status, a.property_id, p.title, p.status AS property_status, EXISTS(SELECT 1 FROM leases l WHERE l.property_id = p.id AND l.status = 'active') AS has_active_lease FROM rental_applications a JOIN properties p ON p.id = a.property_id WHERE a.id = ? AND " . $reviewableStatuses . $ownershipFilter . ' FOR UPDATE');
                $applicationQuery->execute($isLandlord ? [$applicationId, (int) $user['id']] : [$applicationId]);
                $application = $applicationQuery->fetch();
                if (!$application) {
                    throw new InvalidArgumentException($isLandlord ? 'This application is no longer reviewable or is not for one of your properties.' : 'This application is no longer reviewable or does not exist.');
                }
                if ($application['status'] === 'approved' && $status === 'declined' && (bool) $application['has_active_lease']) {
                    throw new InvalidArgumentException('This approved application cannot be released because its property already has an active tenancy.');
                }
                if ($status === 'approved') {
                    if ($application['property_status'] !== 'available' || (bool) $application['has_active_lease']) {
                        throw new InvalidArgumentException('This property is no longer available to approve another application.');
                    }
                    $reserveProperty = $pdo->prepare("UPDATE properties SET status = 'reserved' WHERE id = ? AND status = 'available'");
                    $reserveProperty->execute([(int) $application['property_id']]);
                    if ($reserveProperty->rowCount() !== 1) {
                        throw new InvalidArgumentException('This property was reserved by another decision. Refresh and try again.');
                    }
                }
                $updateCondition = $application['status'] === 'approved' && $status === 'declined'
                    ? "status = 'approved'"
                    : "status IN ('pending', 'in_review')";
                $update = $pdo->prepare('UPDATE rental_applications SET status = ?, reviewed_at = NOW() WHERE id = ? AND ' . $updateCondition);
                $update->execute([$status, $applicationId]);
                if ($update->rowCount() !== 1) {
                    throw new InvalidArgumentException('This application changed before the decision could be saved. Refresh and try again.');
                }
                if ($application['status'] === 'approved' && $status === 'declined') {
                    $otherApproved = $pdo->prepare("SELECT COUNT(*) FROM rental_applications WHERE property_id = ? AND status = 'approved'");
                    $otherApproved->execute([(int) $application['property_id']]);
                    if ((int) $otherApproved->fetchColumn() === 0) {
                        $releaseProperty = $pdo->prepare("UPDATE properties SET status = 'available' WHERE id = ? AND status = 'reserved'");
                        $releaseProperty->execute([(int) $application['property_id']]);
                    }
                }
                if ($application['user_id'] && $application['status'] !== $status) {
                    create_user_notifications(
                        $pdo,
                        [(int) $application['user_id']],
                        $user,
                        'Rental application updated',
                        'Your application for ' . $application['title'] . ' is now ' . str_replace('_', ' ', $status) . '.'
                    );
                }
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $exception;
            }
            flash('Application status updated.');
            redirect($isLandlord ? page_url('landlord') . '#applications' : page_url('operations', ['tab' => 'applications']));
        case 'update_maintenance':
            require_roles($user, ['landlord']);
            $status = (string) ($_POST['status'] ?? '');
            if (!in_array($status, ['open', 'in_progress', 'resolved'], true)) {
                throw new InvalidArgumentException('Choose a valid maintenance status.');
            }
            if ($page !== 'landlord') {
                throw new InvalidArgumentException('Update maintenance requests from your landlord portal.');
            }
            $assignedTicket = $pdo->prepare('SELECT id, tenant_user_id, property_address FROM maintenance_requests WHERE id = ? AND assigned_landlord_id = ?');
            $assignedTicket->execute([(int) ($_POST['id'] ?? 0), (int) $user['id']]);
            $ticket = $assignedTicket->fetch();
            if (!$ticket) {
                throw new InvalidArgumentException('This maintenance request is not assigned to your account or no longer exists.');
            }
            $update = $pdo->prepare('UPDATE maintenance_requests SET status = ? WHERE id = ? AND assigned_landlord_id = ?');
            $update->execute([$status, (int) ($_POST['id'] ?? 0), (int) $user['id']]);
            if ($ticket['tenant_user_id']) {
                create_user_notifications(
                    $pdo,
                    [(int) $ticket['tenant_user_id']],
                    $user,
                    'Maintenance request updated',
                    'Your maintenance request for ' . $ticket['property_address'] . ' is now ' . str_replace('_', ' ', $status) . '.'
                );
            }
            flash('Maintenance status updated.');
            redirect(page_url('landlord', ['tab' => 'maintenance']));
        case 'record_payment':
            require_roles($user, ['super_admin']);
            $pdo->beginTransaction();
            try {
                $invoiceId = (int) ($_POST['id'] ?? 0);
                $invoice = $pdo->prepare("SELECT id, landlord_id, reference, amount FROM landlord_invoices WHERE id = ? AND status <> 'paid' FOR UPDATE");
                $invoice->execute([$invoiceId]);
                $invoiceData = $invoice->fetch();
                if (!$invoiceData) {
                    throw new InvalidArgumentException('This invoice is already paid or no longer exists.');
                }
                $payment = $pdo->prepare('INSERT INTO landlord_payments (invoice_id, recorded_by, amount, method, note) VALUES (?, ?, ?, ?, ?)');
                $payment->execute([$invoiceId, $user['id'], $invoiceData['amount'], 'manual', trim((string) ($_POST['note'] ?? ''))]);
                $update = $pdo->prepare("UPDATE landlord_invoices SET status = 'paid', paid_at = NOW() WHERE id = ?");
                $update->execute([$invoiceId]);
                create_user_notifications(
                    $pdo,
                    [(int) $invoiceData['landlord_id']],
                    $user,
                    'Landlord invoice marked paid',
                    'Invoice ' . $invoiceData['reference'] . ' was marked paid by the property team.'
                );
                $pdo->commit();
            } catch (Throwable $exception) {
                $pdo->rollBack();
                throw $exception;
            }
            flash('Payment recorded and invoice marked paid.');
            redirect(page_url('billing'));
        case 'queue_reminder':
            require_roles($user, ['super_admin']);
            $invoiceId = (int) ($_POST['id'] ?? 0);
            $channels = $_POST['channels'] ?? [];
            $channels = array_values(array_intersect(['email', 'sms'], is_array($channels) ? $channels : []));
            if (!$channels) {
                throw new InvalidArgumentException('Select at least one reminder channel.');
            }
            $check = $pdo->prepare('SELECT id, landlord_id, reference FROM landlord_invoices WHERE id = ?');
            $check->execute([$invoiceId]);
            $invoiceData = $check->fetch();
            if (!$invoiceData) {
                throw new InvalidArgumentException('Invoice not found.');
            }
            $insert = $pdo->prepare('INSERT INTO billing_reminders (invoice_id, created_by, channel, status) VALUES (?, ?, ?, ?)');
            foreach ($channels as $channel) {
                $insert->execute([$invoiceId, $user['id'], $channel, 'queued']);
            }
            create_user_notifications(
                $pdo,
                [(int) $invoiceData['landlord_id']],
                $user,
                'Invoice reminder queued',
                'A reminder for invoice ' . $invoiceData['reference'] . ' was queued by the property team. Delivery depends on the configured email/SMS provider.'
            );
            flash('Reminder queued. Configure an email/SMS delivery provider to send queued reminders.');
            redirect(page_url('billing'));
        case 'create_invoice':
            require_roles($user, ['super_admin']);
            $landlordId = (int) ($_POST['landlord_id'] ?? 0);
            $amount = filter_var($_POST['amount'] ?? null, FILTER_VALIDATE_FLOAT);
            $dueDate = (string) ($_POST['due_date'] ?? '');
            $plan = trim((string) ($_POST['plan_name'] ?? 'Management'));
            if ($amount === false || $amount <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dueDate)) {
                throw new InvalidArgumentException('Choose a landlord, a valid amount, and a due date.');
            }
            $landlord = $pdo->prepare("SELECT id FROM users WHERE id = ? AND role = 'landlord' AND status = 'active'");
            $landlord->execute([$landlordId]);
            if (!$landlord->fetchColumn()) {
                throw new InvalidArgumentException('Choose an active landlord account.');
            }
            $reference = 'INV-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $insert = $pdo->prepare("INSERT INTO landlord_invoices (landlord_id, reference, amount, plan_name, due_date, created_by) VALUES (?, ?, ?, ?, ?, ?)");
            $insert->execute([$landlordId, $reference, $amount, $plan === '' ? 'Management' : $plan, $dueDate, $user['id']]);
            create_user_notifications(
                $pdo,
                [$landlordId],
                $user,
                'New landlord invoice',
                'Invoice ' . $reference . ' is ready for review. Due date: ' . $dueDate . '.'
            );
            flash('Invoice created and saved.');
            redirect(page_url('billing'));
        case 'update_billing_settings':
            require_roles($user, ['super_admin']);
            $days = filter_var($_POST['grace_days'] ?? null, FILTER_VALIDATE_INT);
            if ($days === false || $days < 0 || $days > 60) {
                throw new InvalidArgumentException('Grace period must be between 0 and 60 days.');
            }
            $setting = $pdo->prepare('UPDATE app_settings SET setting_value = ? WHERE setting_key = ?');
            $setting->execute([isset($_POST['auto_hide']) ? '1' : '0', 'auto_hide_unpaid_listings']);
            $setting->execute([(string) $days, 'payment_grace_days']);
            flash('Billing settings saved.');
            redirect(page_url('billing'));
        case 'archive_user':
        case 'suspend_user':
        case 'activate_user':
            require_roles($user, ['super_admin']);
            $userId = (int) ($_POST['id'] ?? 0);
            if ($userId === (int) $user['id']) {
                throw new InvalidArgumentException('You cannot suspend or archive your own account.');
            }
            $nextStatus = $action === 'archive_user' ? 'archived' : ($action === 'suspend_user' ? 'suspended' : 'active');
            $update = $pdo->prepare("UPDATE users SET status = ?, archived_at = IF(? = 'archived', NOW(), IF(? = 'active', NULL, archived_at)) WHERE id = ? AND role <> 'super_admin'");
            $accountQuery = $pdo->prepare("SELECT id, name, status FROM users WHERE id = ? AND role <> 'super_admin'");
            $accountQuery->execute([$userId]);
            $account = $accountQuery->fetch();
            if (!$account) {
                throw new InvalidArgumentException('This account could not be updated.');
            }
            $update->execute([$nextStatus, $nextStatus, $nextStatus, $userId]);
            if ($account['status'] !== $nextStatus) {
                $statusMessage = $nextStatus === 'active' ? 'Your account is active again.' : ($nextStatus === 'suspended' ? 'Your account has been suspended.' : 'Your account has been archived.');
                create_user_notifications(
                    $pdo,
                    [$userId],
                    $user,
                    'Account status updated',
                    $statusMessage . ' Contact the property team if you have questions.'
                );
            }
            flash($action === 'archive_user' ? 'Account archived; historical records were preserved.' : ($action === 'suspend_user' ? 'Account suspended.' : 'Account reactivated.'));
            redirect(page_url('users'));
        case 'create_user':
            require_roles($user, ['super_admin']);
            $name = trim((string) ($_POST['name'] ?? ''));
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            $role = (string) ($_POST['role'] ?? '');
            $password = (string) ($_POST['password'] ?? '');
            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 12 || !in_array($role, ['staff', 'landlord', 'tenant'], true)) {
                throw new InvalidArgumentException('Enter valid user details, choose a role, and use a password of at least 12 characters.');
            }
            $insert = $pdo->prepare("INSERT INTO users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, 'active')");
            $insert->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT), $role]);
            create_user_notifications(
                $pdo,
                [(int) $pdo->lastInsertId()],
                $user,
                'Account created',
                'A ' . str_replace('_', ' ', $role) . ' account was created for you. Sign in to open your workspace.'
            );
            flash('User account created.');
            redirect(page_url('users'));
        case 'reset_password':
            require_roles($user, ['super_admin']);
            $userId = (int) ($_POST['id'] ?? 0);
            $password = (string) ($_POST['password'] ?? '');
            if ($userId < 1 || $userId === (int) $user['id'] || strlen($password) < 12) {
                throw new InvalidArgumentException('Choose an account and enter a temporary password of at least 12 characters.');
            }
            $reset = $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ? AND role <> 'super_admin' AND status <> 'archived'");
            $reset->execute([password_hash($password, PASSWORD_DEFAULT), $userId]);
            if ($reset->rowCount() !== 1) {
                throw new InvalidArgumentException('This account could not be updated. It may be archived or unavailable.');
            }
            create_user_notifications(
                $pdo,
                [$userId],
                $user,
                'Password reset',
                'A Super Admin reset your password. Sign in with the temporary password shared with you and change it promptly.'
            );
            flash('Temporary password saved. Share it securely with the account holder.');
            redirect(page_url('users'));
        default:
            http_response_code(400);
            throw new InvalidArgumentException('Unknown form action.');
    }
}

function save_property(PDO $pdo, array $user): void
{
    $id = (int) ($_POST['id'] ?? 0);
    $isNew = $id === 0;
    $isLandlord = $user['role'] === 'landlord';
    if (!$isLandlord && $id < 1) {
        throw new InvalidArgumentException('Only landlords can add new properties.');
    }
    $ownerId = $isLandlord ? (int) $user['id'] : (int) ($_POST['owner_id'] ?? 0);
    $title = trim((string) ($_POST['title'] ?? ''));
    $typeChoice = (string) ($_POST['type'] ?? '');
    $type = $typeChoice === 'other' ? trim((string) ($_POST['type_details'] ?? '')) : $typeChoice;
    $status = (string) ($_POST['status'] ?? 'draft');
    $rent = filter_var($_POST['rent'] ?? null, FILTER_VALIDATE_FLOAT);
    $currencyCode = strtoupper(trim((string) ($_POST['currency_code'] ?? 'USD')));
    $displayCurrency = strtoupper(trim((string) ($_POST['display_currency'] ?? 'KES')));
    $availabilityDate = trim((string) ($_POST['availability_date'] ?? ''));
    $latitude = trim((string) ($_POST['latitude'] ?? ''));
    $longitude = trim((string) ($_POST['longitude'] ?? ''));
    $knownTypes = ['house', 'apartment', 'townhouse', 'studio'];
    $customTypes = rental_custom_options($pdo, 'property_type');
    if ($typeChoice === 'other' && ($type === '' || strlen($type) > 80)) {
        throw new InvalidArgumentException('Enter a property type between 1 and 80 characters.');
    }
    if ($title === '' || strlen($title) > 180 || $ownerId < 1 || (!in_array($typeChoice, $knownTypes, true) && !in_array($typeChoice, $customTypes, true) && $typeChoice !== 'other') || !in_array($status, ['draft', 'available', 'reserved', 'rented', 'hidden'], true) || $rent === false || $rent <= 0) {
        throw new InvalidArgumentException('Enter a title, a landlord, a valid type/status, and a monthly rent greater than zero.');
    }
    if (!is_supported_currency($pdo, $currencyCode) || !is_supported_currency($pdo, $displayCurrency)) {
        throw new InvalidArgumentException('Choose a supported currency for the rent and its local display estimate.');
    }
    if (($latitude === '') !== ($longitude === '') || ($latitude !== '' && (!is_numeric($latitude) || !is_numeric($longitude) || (float) $latitude < -90 || (float) $latitude > 90 || (float) $longitude < -180 || (float) $longitude > 180))) {
        throw new InvalidArgumentException('Enter both valid map coordinates or leave both blank.');
    }
    if ($latitude !== '') {
        $latitude = number_format((float) $latitude, 7, '.', '');
        $longitude = number_format((float) $longitude, 7, '.', '');
    }
    $owner = $pdo->prepare("SELECT id FROM users WHERE id = ? AND role = 'landlord' AND status = 'active'");
    $owner->execute([$ownerId]);
    if (!$owner->fetchColumn()) {
        $retainedOwner = $pdo->prepare("SELECT u.id FROM properties p JOIN users u ON u.id = p.owner_id AND u.role = 'landlord' WHERE p.id = ? AND p.owner_id = ?");
        $retainedOwner->execute([$id, $ownerId]);
        if ($isLandlord || $id < 1 || !$retainedOwner->fetchColumn()) {
            throw new InvalidArgumentException('Choose an active landlord account for this property, or keep its current landlord while editing.');
        }
    }
    $hasActiveLease = false;
    $isReserved = false;
    if ($isLandlord && $id > 0) {
        $ownedProperty = $pdo->prepare("SELECT p.id, p.status, EXISTS(SELECT 1 FROM leases l WHERE l.property_id = p.id AND l.status = 'active') AS has_active_lease, EXISTS(SELECT 1 FROM rental_applications a WHERE a.property_id = p.id AND a.status = 'approved') AS has_approved_application FROM properties p WHERE p.id = ? AND p.owner_id = ?");
        $ownedProperty->execute([$id, $ownerId]);
        $ownedProperty = $ownedProperty->fetch();
        if (!$ownedProperty) {
            throw new InvalidArgumentException('You can only update properties linked to your account.');
        }
        $hasActiveLease = (bool) $ownedProperty['has_active_lease'];
        $isReserved = $ownedProperty['status'] === 'reserved' || (bool) $ownedProperty['has_approved_application'];
        if ($hasActiveLease) {
            $status = 'rented';
        } elseif ($isReserved) {
            $status = 'reserved';
        }
    } elseif ($isLandlord) {
        $status = in_array($status, ['draft', 'available'], true) ? $status : 'draft';
    }
    $allowedStatuses = $isLandlord ? ($hasActiveLease ? ['rented'] : ($isReserved ? ['reserved'] : ['draft', 'available', 'hidden'])) : ['draft', 'available', 'reserved', 'rented', 'hidden'];
    if (!in_array($status, $allowedStatuses, true)) {
        throw new InvalidArgumentException('Choose a valid property status.');
    }
    $services = array_key_exists('service_name', $_POST) ? normalize_property_services($_POST) : null;
    $baseSlug = strtolower(trim(preg_replace('/[^a-z0-9]+/i', '-', $title), '-'));
    $slug = $baseSlug !== '' ? $baseSlug : 'property';
    $slugQuery = $pdo->prepare('SELECT id FROM properties WHERE slug = ? AND id <> ? LIMIT 1');
    $suffix = 2;
    do {
        $slugQuery->execute([$slug, $id]);
        if (!$slugQuery->fetchColumn()) {
            break;
        }
        $slug = $baseSlug . '-' . $suffix++;
    } while (true);
    $photo = store_upload('property_photo', false, false, true);

    $pdo->beginTransaction();
    try {
        if ($id > 0) {
            $lockSql = "SELECT p.status, EXISTS(SELECT 1 FROM leases l WHERE l.property_id = p.id AND l.status = 'active') AS has_active_lease, EXISTS(SELECT 1 FROM rental_applications a WHERE a.property_id = p.id AND a.status = 'approved') AS has_approved_application FROM properties p WHERE p.id = ?";
            if ($isLandlord) {
                $lockSql .= ' AND p.owner_id = ?';
            }
            $lockedProperty = $pdo->prepare($lockSql . ' FOR UPDATE');
            $lockedProperty->execute($isLandlord ? [$id, $ownerId] : [$id]);
            $lockedProperty = $lockedProperty->fetch();
            if (!$lockedProperty) {
                throw new InvalidArgumentException($isLandlord ? 'You can only update properties linked to your account.' : 'This property could not be found.');
            }
            if ((bool) $lockedProperty['has_active_lease']) {
                $status = 'rented';
            } elseif ((bool) $lockedProperty['has_approved_application'] || ($isLandlord && $lockedProperty['status'] === 'reserved')) {
                $status = 'reserved';
            }
        }
        if ($typeChoice === 'other') {
            $type = save_rental_custom_option($pdo, 'property_type', $type, (int) $user['id']);
        }
        if ($id > 0) {
            $where = $isLandlord ? ' WHERE id = ? AND owner_id = ?' : ' WHERE id = ?';
            $statement = $pdo->prepare('UPDATE properties SET owner_id = ?, title = ?, slug = ?, description = ?, address = ?, neighborhood = ?, city = ?, property_type = ?, monthly_rent = ?, currency_code = ?, display_currency = ?, bedrooms = ?, bathrooms = ?, area_sqft = ?, availability_date = ?, status = ?, latitude = ?, longitude = ?' . $where);
            $parameters = [$ownerId, $title, $slug, trim((string) ($_POST['description'] ?? '')), trim((string) ($_POST['address'] ?? '')), trim((string) ($_POST['neighborhood'] ?? '')), trim((string) ($_POST['city'] ?? '')), $type, $rent, $currencyCode, $displayCurrency, (int) ($_POST['bedrooms'] ?? 0), (int) ($_POST['bathrooms'] ?? 0), (int) ($_POST['area_sqft'] ?? 0), $availabilityDate !== '' ? $availabilityDate : null, $status, $latitude !== '' ? $latitude : null, $longitude !== '' ? $longitude : null, $id];
            if ($isLandlord) {
                $parameters[] = $ownerId;
            }
            $statement->execute($parameters);
        } else {
            $statement = $pdo->prepare('INSERT INTO properties (owner_id, title, slug, description, address, neighborhood, city, property_type, monthly_rent, currency_code, display_currency, bedrooms, bathrooms, area_sqft, availability_date, status, latitude, longitude) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $statement->execute([$ownerId, $title, $slug, trim((string) ($_POST['description'] ?? '')), trim((string) ($_POST['address'] ?? '')), trim((string) ($_POST['neighborhood'] ?? '')), trim((string) ($_POST['city'] ?? '')), $type, $rent, $currencyCode, $displayCurrency, (int) ($_POST['bedrooms'] ?? 0), (int) ($_POST['bathrooms'] ?? 0), (int) ($_POST['area_sqft'] ?? 0), $availabilityDate !== '' ? $availabilityDate : null, $status, $latitude !== '' ? $latitude : null, $longitude !== '' ? $longitude : null]);
            $id = (int) $pdo->lastInsertId();
        }

        if ($photo) {
            $clearCover = $pdo->prepare('UPDATE property_photos SET is_cover = 0 WHERE property_id = ?');
            $clearCover->execute([$id]);
            $insertPhoto = $pdo->prepare('INSERT INTO property_photos (property_id, storage_path, alt_text, is_cover) VALUES (?, ?, ?, 1)');
            $insertPhoto->execute([$id, $photo['path'], $title]);
        }
        if ($services !== null) {
            $deleteServices = $pdo->prepare('DELETE FROM property_services WHERE property_id = ?');
            $deleteServices->execute([$id]);
            $insertService = $pdo->prepare('INSERT INTO property_services (property_id, name, price) VALUES (?, ?, ?)');
            foreach ($services as $service) {
                $insertService->execute([$id, $service['name'], $service['price']]);
            }
        }
        if ($isLandlord && $isNew) {
            create_user_notifications(
                $pdo,
                active_user_ids_for_roles($pdo, ['super_admin', 'staff']),
                $user,
                'New landlord property',
                $user['name'] . ' added a property listing: ' . $title . '.'
            );
        } elseif (!$isLandlord) {
            create_user_notifications(
                $pdo,
                [$ownerId],
                $user,
                'Property listing updated',
                'The property team updated the listing for ' . $title . '.'
            );
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        discard_upload($photo);
        throw $exception;
    }

    flash($isNew ? 'Property added.' : 'Property updated.');
    redirect($isLandlord ? page_url('landlord') : page_url('operations', ['tab' => 'listings']));
}

function normalize_property_services(array $post): array
{
    $names = $post['service_name'] ?? [];
    $priceTypes = $post['service_price_type'] ?? [];
    $prices = $post['service_price'] ?? [];
    if (!is_array($names) || !is_array($priceTypes) || !is_array($prices)) {
        throw new InvalidArgumentException('Check the property services and try again.');
    }
    $services = [];
    $seen = [];
    foreach ($names as $index => $rawName) {
        $name = trim((string) $rawName);
        $priceType = (string) ($priceTypes[$index] ?? 'free');
        $rawPrice = trim((string) ($prices[$index] ?? ''));
        if ($name === '' && $rawPrice === '' && $priceType === 'free') {
            continue;
        }
        if ($name === '' || strlen($name) > 120 || !in_array($priceType, ['free', 'paid'], true)) {
            throw new InvalidArgumentException('Enter a name and valid price for each property service.');
        }
        $key = strtolower($name);
        if (isset($seen[$key])) {
            throw new InvalidArgumentException('Each property service must have a unique name.');
        }
        $seen[$key] = true;
        $price = 0.0;
        if ($priceType === 'paid') {
            $price = filter_var($rawPrice, FILTER_VALIDATE_FLOAT);
            if ($price === false || $price <= 0 || $price > 9999999999.99 || round($price, 2) !== (float) $price) {
                throw new InvalidArgumentException('Enter a valid positive price for each paid service.');
            }
        }
        $services[] = ['name' => $name, 'price' => $price];
    }
    return $services;
}

function delete_landlord_property(PDO $pdo, array $user): void
{
    if (($_GET['page'] ?? '') !== 'landlord') {
        throw new InvalidArgumentException('Remove properties from your landlord portal.');
    }
    $propertyId = (int) ($_POST['id'] ?? 0);
    if ($propertyId < 1) {
        throw new InvalidArgumentException('Choose a property to remove.');
    }
    $pdo->beginTransaction();
    try {
        $propertyQuery = $pdo->prepare('SELECT id FROM properties WHERE id = ? AND owner_id = ? FOR UPDATE');
        $propertyQuery->execute([$propertyId, (int) $user['id']]);
        if (!$propertyQuery->fetchColumn()) {
            throw new InvalidArgumentException('You can only remove properties linked to your account.');
        }
        $linkedRecords = $pdo->prepare('SELECT (SELECT COUNT(*) FROM leases WHERE property_id = ?) + (SELECT COUNT(*) FROM rental_applications WHERE property_id = ?) + (SELECT COUNT(*) FROM maintenance_requests WHERE property_id = ?)');
        $linkedRecords->execute([$propertyId, $propertyId, $propertyId]);
        if ((int) $linkedRecords->fetchColumn() > 0) {
            $hideProperty = $pdo->prepare("UPDATE properties SET status = 'hidden' WHERE id = ? AND owner_id = ?");
            $hideProperty->execute([$propertyId, (int) $user['id']]);
            $message = 'This property has linked lease, application, or maintenance records, so it was hidden instead of permanently deleted.';
        } else {
            $photoQuery = $pdo->prepare('SELECT storage_path FROM property_photos WHERE property_id = ?');
            $photoQuery->execute([$propertyId]);
            $photoPaths = $photoQuery->fetchAll(PDO::FETCH_COLUMN);
            $contractTemplateQuery = $pdo->prepare('SELECT storage_path FROM property_contracts WHERE property_id = ?');
            $contractTemplateQuery->execute([$propertyId]);
            $contractTemplatePath = $contractTemplateQuery->fetchColumn() ?: null;
            $deleteProperty = $pdo->prepare('DELETE FROM properties WHERE id = ? AND owner_id = ?');
            $deleteProperty->execute([$propertyId, (int) $user['id']]);
            if ($deleteProperty->rowCount() !== 1) {
                throw new InvalidArgumentException('This property could not be deleted.');
            }
            $message = 'Property deleted.';
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
    if (isset($photoPaths)) {
        foreach ($photoPaths as $photoPath) {
            if (preg_match('#^uploads/[a-f0-9]{48}\.(?:jpg|png|webp)$#D', (string) $photoPath)) {
                discard_upload(['path' => $photoPath]);
            }
        }
    }
    if (!empty($contractTemplatePath)) {
        discard_contract_file_if_unreferenced($pdo, $contractTemplatePath);
    }
    flash($message);
    redirect(page_url('landlord'));
}

function discard_contract_file_if_unreferenced(PDO $pdo, string $path): void
{
    if (!preg_match('#^storage/private/[a-f0-9]{48}\.pdf$#D', $path)) {
        return;
    }

    $references = $pdo->prepare('SELECT (SELECT COUNT(*) FROM lease_contracts WHERE storage_path = ?) + (SELECT COUNT(*) FROM property_contracts WHERE storage_path = ?)');
    $references->execute([$path, $path]);
    if ((int) $references->fetchColumn() === 0) {
        discard_upload(['path' => $path]);
    }
}

function upload_property_photos(PDO $pdo, array $user): void
{
    if (($_GET['page'] ?? '') !== 'landlord') {
        throw new InvalidArgumentException('Add property photos from your landlord workspace.');
    }
    $propertyId = (int) ($_POST['property_id'] ?? 0);
    if ($propertyId < 1) {
        throw new InvalidArgumentException('Choose a property before adding photos.');
    }
    $ownerProperty = $pdo->prepare('SELECT id FROM properties WHERE id = ? AND owner_id = ?');
    $ownerProperty->execute([$propertyId, (int) $user['id']]);
    if (!$ownerProperty->fetchColumn()) {
        throw new InvalidArgumentException('You can only add photos to your own properties.');
    }

    $uploads = store_uploads('property_photos', false, true, 5);
    if (!$uploads) {
        throw new InvalidArgumentException('Choose at least one JPG, PNG, or WebP photo.');
    }

    try {
        $pdo->beginTransaction();
        $propertyQuery = $pdo->prepare('SELECT id, title FROM properties WHERE id = ? AND owner_id = ? FOR UPDATE');
        $propertyQuery->execute([$propertyId, (int) $user['id']]);
        $property = $propertyQuery->fetch();
        if (!$property) {
            throw new InvalidArgumentException('You can only add photos to your own properties.');
        }

        $coverQuery = $pdo->prepare('SELECT id FROM property_photos WHERE property_id = ? AND is_cover = 1 LIMIT 1 FOR UPDATE');
        $coverQuery->execute([$propertyId]);
        $hasCover = (bool) $coverQuery->fetchColumn();
        $insertPhoto = $pdo->prepare('INSERT INTO property_photos (property_id, storage_path, alt_text, is_cover) VALUES (?, ?, ?, ?)');
        foreach ($uploads as $index => $upload) {
            $insertPhoto->execute([$propertyId, $upload['path'], $property['title'], !$hasCover && $index === 0 ? 1 : 0]);
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        foreach ($uploads as $upload) {
            discard_upload($upload);
        }
        throw $exception;
    }

    flash(count($uploads) . ' property photo' . (count($uploads) === 1 ? '' : 's') . ' added.');
    redirect(page_url('landlord') . '#property-' . $propertyId);
}

function upload_property_contract_template(PDO $pdo, array $user): void
{
    if (($_GET['page'] ?? '') !== 'landlord-property') {
        throw new InvalidArgumentException('Manage property contract templates from the owner property view.');
    }
    $propertyId = (int) ($_POST['property_id'] ?? 0);
    $propertyQuery = $pdo->prepare('SELECT id, title FROM properties WHERE id = ? AND owner_id = ?');
    $propertyQuery->execute([$propertyId, (int) $user['id']]);
    $property = $propertyQuery->fetch();
    if (!$property) {
        throw new InvalidArgumentException('You can only manage contract templates for your own properties.');
    }

    $upload = store_upload('property_contract', true, true);
    if ($upload['mime'] !== 'application/pdf') {
        discard_upload($upload);
        throw new InvalidArgumentException('Property contract templates must be PDF files.');
    }

    $oldPath = null;
    $seededTenantIds = [];
    try {
        $pdo->beginTransaction();
        $existing = $pdo->prepare('SELECT storage_path FROM property_contracts WHERE property_id = ? FOR UPDATE');
        $existing->execute([$propertyId]);
        $oldPath = $existing->fetchColumn() ?: null;
        $saveTemplate = $pdo->prepare('INSERT INTO property_contracts (property_id, uploaded_by, storage_path, original_name, mime_type, file_size) VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE uploaded_by = VALUES(uploaded_by), storage_path = VALUES(storage_path), original_name = VALUES(original_name), mime_type = VALUES(mime_type), file_size = VALUES(file_size), uploaded_at = NOW()');
        $saveTemplate->execute([$propertyId, (int) $user['id'], $upload['path'], $upload['original_name'], $upload['mime'], $upload['size']]);

        $leases = $pdo->prepare("SELECT id, tenant_user_id FROM leases WHERE property_id = ? AND status = 'active'");
        $leases->execute([$propertyId]);
        $saveLeaseContract = $pdo->prepare('INSERT INTO lease_contracts (lease_id, uploaded_by, storage_path, original_name, mime_type, file_size) VALUES (?, ?, ?, ?, ?, ?)');
        $findLeaseContract = $pdo->prepare('SELECT id FROM lease_contracts WHERE lease_id = ?');
        foreach ($leases->fetchAll() as $lease) {
            $findLeaseContract->execute([(int) $lease['id']]);
            if ($findLeaseContract->fetchColumn()) {
                continue;
            }
            $saveLeaseContract->execute([(int) $lease['id'], (int) $user['id'], $upload['path'], $upload['original_name'], $upload['mime'], $upload['size']]);
            if ($lease['tenant_user_id']) {
                $seededTenantIds[] = (int) $lease['tenant_user_id'];
            }
        }
        create_user_notifications(
            $pdo,
            $seededTenantIds,
            $user,
            'Tenancy contract available',
            'A tenancy contract for ' . $property['title'] . ' is now available in your tenant portal.'
        );
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        discard_upload($upload);
        throw $exception;
    }

    if ($oldPath && $oldPath !== $upload['path']) {
        discard_contract_file_if_unreferenced($pdo, $oldPath);
    }
    flash($oldPath ? 'Property contract template replaced. Existing lease contracts were preserved; tenants without a contract received this template.' : 'Property contract template saved and assigned to active leases that did not have a contract.');
    redirect(page_url('landlord-property', ['id' => $propertyId]));
}

function upload_lease_contract(PDO $pdo, array $user): void
{
    if (($_GET['page'] ?? '') !== 'landlord') {
        throw new InvalidArgumentException('Upload lease contracts from your landlord portal.');
    }
    $leaseId = (int) ($_POST['lease_id'] ?? 0);
    $leaseQuery = $pdo->prepare("SELECT l.id, l.tenant_user_id, p.title FROM leases l JOIN properties p ON p.id = l.property_id WHERE l.id = ? AND l.landlord_user_id = ? AND l.status = 'active'");
    $leaseQuery->execute([$leaseId, (int) $user['id']]);
    $lease = $leaseQuery->fetch();
    if (!$lease) {
        throw new InvalidArgumentException('Choose an active tenancy linked to your landlord account.');
    }
    $upload = store_upload('lease_contract', true, true);
    if ($upload['mime'] !== 'application/pdf') {
        discard_upload($upload);
        throw new InvalidArgumentException('Lease contracts must be PDF files.');
    }
    $oldPath = null;
    $pdo->beginTransaction();
    try {
        $existing = $pdo->prepare('SELECT storage_path FROM lease_contracts WHERE lease_id = ? FOR UPDATE');
        $existing->execute([$leaseId]);
        $oldPath = $existing->fetchColumn() ?: null;
        $saveContract = $pdo->prepare('INSERT INTO lease_contracts (lease_id, uploaded_by, storage_path, original_name, mime_type, file_size) VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE uploaded_by = VALUES(uploaded_by), storage_path = VALUES(storage_path), original_name = VALUES(original_name), mime_type = VALUES(mime_type), file_size = VALUES(file_size), uploaded_at = NOW()');
        $saveContract->execute([$leaseId, (int) $user['id'], $upload['path'], $upload['original_name'], $upload['mime'], $upload['size']]);
        if ($lease['tenant_user_id']) {
            create_user_notifications(
                $pdo,
                [(int) $lease['tenant_user_id']],
                $user,
                $oldPath ? 'Tenancy contract updated' : 'Tenancy contract available',
                'A tenancy contract for ' . $lease['title'] . ' is available in your tenant portal.'
            );
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        discard_upload($upload);
        throw $exception;
    }
    if ($oldPath && $oldPath !== $upload['path']) {
        discard_contract_file_if_unreferenced($pdo, $oldPath);
    }
    flash($oldPath ? 'Lease contract replaced.' : 'Lease contract uploaded. The tenant can now download it and submit rent references.');
    redirect(page_url('landlord', ['tab' => 'contracts']));
}
