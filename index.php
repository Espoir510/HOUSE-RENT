<?php
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/actions.php';

$pages = ['home', 'rentals', 'property', 'landlord-property', 'application', 'landlords', 'landlord', 'tenant-payments', 'notifications', 'support', 'about', 'admin', 'users', 'billing', 'operations', 'login', 'register', 'setup', 'property-edit', 'document', 'contract'];
$page = isset($_GET['page']) && in_array($_GET['page'], $pages, true) ? $_GET['page'] : 'home';
$isAdmin = in_array($page, ['admin', 'users', 'billing', 'operations', 'property-edit'], true);
$pdo = null;
try {
    $pdo = db();
    $superAdminCount = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'super_admin'")->fetchColumn();
} catch (PDOException $exception) {
    error_log('Haven & Key database connection failed: ' . $exception->getMessage());
    http_response_code(503);
    ?><!doctype html><html lang="en"><meta charset="utf-8"><title>Database setup required</title><body style="font:16px Arial;max-width:680px;margin:12vh auto;padding:24px;color:#243b30"><h1>Database setup required</h1><p>Create the <strong>haven_key</strong> database by importing <code>database/schema.sql</code> in phpMyAdmin, then check your XAMPP database settings and refresh.</p><p>See <code>README.md</code> for setup instructions. Database errors are recorded in the PHP error log.</p></body></html><?php
    exit;
}

$exchangeRateSnapshot = load_exchange_rate_snapshot($pdo);
$currencyOptions = exchange_rate_currency_codes($exchangeRateSnapshot);
$propertyTypeOptions = rental_custom_options($pdo, 'property_type');
$employmentStatusOptions = rental_custom_options($pdo, 'employment_status');
$incomeSourceOptions = rental_custom_options($pdo, 'income_source');
$setupRequired = $superAdminCount === 0;
if ($setupRequired && in_array($page, ['login', 'admin', 'users', 'billing', 'operations', 'property-edit', 'landlord', 'landlord-property'], true)) {
    redirect(page_url('setup'));
}
if (!$setupRequired && $page === 'setup') {
    redirect(page_url('login'));
}
$currentUser = current_user($pdo);
if ($currentUser && in_array($page, ['login', 'register', 'setup'], true)) {
    redirect(page_url(in_array($currentUser['role'], ['super_admin', 'staff'], true) ? 'admin' : ($currentUser['role'] === 'landlord' ? 'landlord' : ($currentUser['role'] === 'tenant' ? 'tenant-payments' : 'support'))));
}
$protectedRoutes = ['admin', 'users', 'billing', 'operations', 'property-edit', 'document', 'contract', 'landlord', 'landlord-property', 'tenant-payments', 'notifications'];
if (in_array($page, $protectedRoutes, true)) {
    if (!$currentUser) {
        redirect(page_url($setupRequired ? 'setup' : 'login'));
    }
    if ($page === 'landlord') {
        require_roles($currentUser, ['landlord']);
    } elseif ($page === 'landlord-property') {
        require_roles($currentUser, ['landlord']);
    } elseif ($page === 'tenant-payments') {
        require_roles($currentUser, ['tenant']);
    } elseif ($page === 'property-edit' && $currentUser['role'] === 'landlord') {
        require_roles($currentUser, ['landlord']);
    } elseif ($page === 'contract') {
        require_roles($currentUser, ['landlord', 'tenant', 'staff', 'super_admin']);
    } elseif ($page === 'notifications') {
        require_roles($currentUser, ['super_admin', 'staff', 'landlord', 'tenant']);
    } elseif (in_array($page, ['users', 'billing'], true)) {
        require_roles($currentUser, ['super_admin']);
    } else {
        require_roles($currentUser, ['super_admin', 'staff']);
    }
}
if ($page === 'property-edit' && (int) ($_GET['id'] ?? 0) < 1) {
    redirect($currentUser && $currentUser['role'] === 'landlord' ? page_url('landlord') : page_url('operations', ['tab' => 'listings']));
}
if ($page === 'landlord-property' && (int) ($_GET['id'] ?? 0) < 1) {
    redirect(page_url('landlord'));
}

if ($page === 'document' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    require_roles($currentUser, ['super_admin', 'staff']);
    $documentId = (int) ($_GET['id'] ?? 0);
    $document = $pdo->prepare('SELECT storage_path, original_name, mime_type FROM application_documents WHERE id = ?');
    $document->execute([$documentId]);
    $file = $document->fetch();
    $path = $file ? realpath(__DIR__ . '/' . $file['storage_path']) : false;
    $privateDirectory = realpath(__DIR__ . '/storage/private');
    if (!$file || !$path || !$privateDirectory || strpos($path, $privateDirectory . DIRECTORY_SEPARATOR) !== 0 || !is_file($path)) {
        http_response_code(404);
        exit('Document not found.');
    }
    header('Content-Type: ' . $file['mime_type']);
    header('Content-Disposition: attachment; filename="' . str_replace('"', '', basename($file['original_name'])) . '"');
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}
if ($page === 'contract' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $contractId = (int) ($_GET['id'] ?? 0);
    $contractQuery = $pdo->prepare('SELECT c.storage_path, c.original_name, c.mime_type, l.landlord_user_id, l.tenant_user_id FROM lease_contracts c JOIN leases l ON l.id = c.lease_id WHERE c.id = ?');
    $contractQuery->execute([$contractId]);
    $contract = $contractQuery->fetch();
    $isStaff = in_array($currentUser['role'], ['staff', 'super_admin'], true);
    $hasAccess = $contract && ($isStaff || (int) $contract['landlord_user_id'] === (int) $currentUser['id'] || (int) $contract['tenant_user_id'] === (int) $currentUser['id']);
    $path = $hasAccess ? realpath(__DIR__ . '/' . $contract['storage_path']) : false;
    $privateDirectory = realpath(__DIR__ . '/storage/private');
    if (!$hasAccess || !$path || !$privateDirectory || strpos($path, $privateDirectory . DIRECTORY_SEPARATOR) !== 0 || !is_file($path) || $contract['mime_type'] !== 'application/pdf') {
        http_response_code(404);
        exit('Lease contract not found.');
    }
    $filename = str_replace(['"', "\r", "\n"], '', basename($contract['original_name']));
    $disposition = (string) ($_GET['download'] ?? '') === '1' ? 'attachment' : 'inline';
    header('Content-Type: application/pdf');
    header('Content-Disposition: ' . $disposition . '; filename="' . $filename . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        handle_post($pdo, $page, $currentUser);
    } catch (InvalidArgumentException $exception) {
        flash($exception->getMessage(), 'error');
    } catch (PDOException $exception) {
        error_log('Haven & Key database write failed: ' . $exception->getMessage());
        flash('The change could not be saved. Check that the submitted details are unique and valid.', 'error');
    } catch (RuntimeException $exception) {
        error_log('Haven & Key operation failed: ' . $exception->getMessage());
        flash($exception->getMessage(), 'error');
    }
    $returnParams = [];
    if (isset($_GET['id'])) {
        $returnParams['id'] = (int) $_GET['id'];
    }
    if (isset($_GET['tab'])) {
        $returnParams['tab'] = $_GET['tab'];
    }
    redirect(page_url($page, $returnParams));
}

$flashMessage = take_flash();
$authRole = in_array($_GET['role'] ?? '', ['tenant', 'landlord', 'admin'], true) ? (string) $_GET['role'] : '';
$locationFilter = trim((string) ($_GET['location'] ?? ''));
$typeFilter = strtolower(trim((string) ($_GET['type'] ?? '')));
$typeOtherFilter = trim((string) ($_GET['type_other'] ?? ''));
$minRentFilter = max(0, min(10000000000, (int) ($_GET['min_rent'] ?? 0)));
$maxRentFilter = max(0, min(10000000000, (int) ($_GET['max_rent'] ?? ($_GET['budget'] ?? 0))));
$filterCurrency = strtoupper(trim((string) ($_GET['currency'] ?? 'KES')));
if (!in_array($filterCurrency, $currencyOptions, true)) {
    $filterCurrency = 'KES';
}
$bedroomsFilter = max(0, min(10, (int) ($_GET['bedrooms'] ?? 0)));
$autoHide = (string) $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key = 'auto_hide_unpaid_listings'")->fetchColumn() === '1';
$graceDays = (int) $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key = 'payment_grace_days'")->fetchColumn();
$propertyQuery = $pdo->prepare("SELECT p.id, p.title AS name, CONCAT_WS(', ', NULLIF(p.neighborhood, ''), p.city) AS location, p.monthly_rent AS price, p.currency_code, p.display_currency, p.bedrooms AS beds, p.bathrooms AS baths, p.area_sqft AS area, p.property_type AS type, p.description, p.address, p.availability_date, p.status, p.owner_id, p.latitude, p.longitude, COALESCE(photo.storage_path, 'assets/images/property-placeholder.svg') AS image FROM properties p JOIN users owner ON owner.id = p.owner_id AND owner.role = 'landlord' AND owner.status = 'active' LEFT JOIN property_photos photo ON photo.property_id = p.id AND photo.is_cover = 1 WHERE p.status = 'available' AND (? = 0 OR NOT EXISTS (SELECT 1 FROM landlord_invoices i WHERE i.landlord_id = p.owner_id AND i.status = 'due' AND DATEDIFF(CURRENT_DATE, i.due_date) > ?)) ORDER BY p.created_at DESC");
$propertyQuery->execute([$autoHide ? 1 : 0, max(0, $graceDays)]);
$properties = property_photo_galleries($pdo, $propertyQuery->fetchAll());
$landlordCount = (int) $pdo->query("SELECT COUNT(DISTINCT p.owner_id) FROM properties p JOIN users u ON u.id = p.owner_id WHERE p.status = 'available' AND u.status = 'active'")->fetchColumn();
$filteredProperties = array_values(array_filter($properties, function ($property) use ($locationFilter, $typeFilter, $typeOtherFilter, $minRentFilter, $maxRentFilter, $bedroomsFilter, $filterCurrency, $exchangeRateSnapshot) {
    $matchesLocation = $locationFilter === '' || stripos($property['location'] . ' ' . $property['name'], $locationFilter) !== false;
    $propertyType = strtolower($property['type']);
    $matchesType = $typeFilter === ''
        || ($typeFilter === 'other'
            ? ($typeOtherFilter === ''
                ? !in_array($propertyType, ['house', 'apartment'], true)
                : $propertyType === strtolower($typeOtherFilter))
            : $propertyType === $typeFilter);
    $filterPrice = convert_currency((float) $property['price'], $property['currency_code'], $filterCurrency, $exchangeRateSnapshot);
    $matchesPrice = ($minRentFilter === 0 && $maxRentFilter === 0) || ($filterPrice !== null && ($minRentFilter === 0 || $filterPrice >= $minRentFilter) && ($maxRentFilter === 0 || $filterPrice <= $maxRentFilter));
    $matchesBedrooms = $bedroomsFilter === 0 || (int) $property['beds'] >= $bedroomsFilter;
    return $matchesLocation && $matchesType && $matchesPrice && $matchesBedrooms;
}));
$mapProperties = array_values(array_filter(array_map('map_marker', $filteredProperties)));
$propertyId = (int) ($_GET['id'] ?? 0);
$selectedProperty = null;
foreach ($properties as $property) {
    if ((int) $property['id'] === $propertyId) {
        $selectedProperty = $property;
        break;
    }
}
if ($page === 'property' && !$selectedProperty) {
    http_response_code(404);
}
$detailMapProperties = $selectedProperty ? array_values(array_filter([map_marker($selectedProperty)])) : [];
$selectedPhotos = $selectedProperty ? $selectedProperty['photos'] : [];
$landlordProperty = null;
$landlordPropertyPhotos = [];
$landlordPropertyServices = [];
$landlordPropertyContract = null;
if ($page === 'landlord-property' && $currentUser && $currentUser['role'] === 'landlord') {
    $landlordPropertyQuery = $pdo->prepare("SELECT p.*, p.monthly_rent AS price, p.bedrooms AS beds, p.bathrooms AS baths, p.area_sqft AS area, p.property_type AS type, CONCAT_WS(', ', NULLIF(p.neighborhood, ''), p.city) AS location, (SELECT storage_path FROM property_photos ph WHERE ph.property_id = p.id AND ph.is_cover = 1 ORDER BY ph.id DESC LIMIT 1) AS cover_photo, EXISTS(SELECT 1 FROM leases l WHERE l.property_id = p.id AND l.status = 'active') AS has_active_lease FROM properties p WHERE p.id = ? AND p.owner_id = ?");
    $landlordPropertyQuery->execute([$propertyId, (int) $currentUser['id']]);
    $landlordProperty = $landlordPropertyQuery->fetch() ?: null;
    if (!$landlordProperty) {
        http_response_code(404);
    } else {
        $landlordPhotosQuery = $pdo->prepare('SELECT storage_path FROM property_photos WHERE property_id = ? ORDER BY is_cover DESC, id ASC');
        $landlordPhotosQuery->execute([(int) $landlordProperty['id']]);
        $landlordPropertyPhotos = array_column($landlordPhotosQuery->fetchAll(), 'storage_path') ?: ['assets/images/property-placeholder.svg'];
        $landlordServicesQuery = $pdo->prepare('SELECT name, price FROM property_services WHERE property_id = ? ORDER BY name');
        $landlordServicesQuery->execute([(int) $landlordProperty['id']]);
        $landlordPropertyServices = $landlordServicesQuery->fetchAll();
        $landlordContractQuery = $pdo->prepare('SELECT original_name, uploaded_at FROM property_contracts WHERE property_id = ?');
        $landlordContractQuery->execute([(int) $landlordProperty['id']]);
        $landlordPropertyContract = $landlordContractQuery->fetch() ?: null;
    }
}
$isAdmin = $isAdmin && $currentUser && in_array($currentUser['role'], ['super_admin', 'staff'], true);
$isLandlordWorkspace = $currentUser && $currentUser['role'] === 'landlord' && in_array($page, ['landlord', 'landlord-property', 'property-edit', 'notifications'], true);
$notificationUnreadCount = 0;
$notificationRows = [];
$messageRecipientUsers = [];
if ($currentUser) {
    $unreadCountQuery = $pdo->prepare('SELECT COUNT(*) FROM user_notifications WHERE recipient_id = ? AND read_at IS NULL');
    $unreadCountQuery->execute([(int) $currentUser['id']]);
    $notificationUnreadCount = (int) $unreadCountQuery->fetchColumn();
    if ($page === 'notifications') {
        $inboxQuery = $pdo->prepare('SELECT id, sender_name, sender_role, notification_type, title, body, created_at, read_at FROM user_notifications WHERE recipient_id = ? ORDER BY created_at DESC, id DESC LIMIT 100');
        $inboxQuery->execute([(int) $currentUser['id']]);
        $notificationRows = $inboxQuery->fetchAll();
        if ($currentUser['role'] === 'landlord') {
            $recipientQuery = $pdo->prepare("SELECT DISTINCT tenant.id, tenant.name, tenant.email FROM leases l JOIN users tenant ON tenant.id = l.tenant_user_id AND tenant.role = 'tenant' AND tenant.status = 'active' WHERE l.landlord_user_id = ? AND l.status = 'active' ORDER BY tenant.name");
            $recipientQuery->execute([(int) $currentUser['id']]);
            $messageRecipientUsers = $recipientQuery->fetchAll();
        } elseif (in_array($currentUser['role'], ['super_admin', 'staff'], true)) {
            $recipientQuery = $pdo->prepare("SELECT id, name, email, role FROM users WHERE status = 'active' AND id <> ? ORDER BY role, name");
            $recipientQuery->execute([(int) $currentUser['id']]);
            $messageRecipientUsers = $recipientQuery->fetchAll();
        }
    }
}
$tab = in_array($_GET['tab'] ?? '', ['listings', 'applications', 'payments'], true) ? $_GET['tab'] : 'listings';
$adminStats = [];
$userRows = [];
$invoiceRows = [];
$applicationRows = [];
$invoiceTotals = ['collected' => 0, 'overdue' => 0, 'upcoming' => 0];
$activeLandlords = [];
$adminProperties = [];
$documentRows = [];
$recentApplications = [];
$recentUsers = [];
$overdueInvoices = [];
$upcomingInvoices = [];
$tenantPaymentRows = [];
$pendingRentPayments = [];
$activeTenantUsers = [];
$availableProperties = [];
$landlordLeases = [];
$landlordMaintenanceRows = [];
$tenantMaintenanceLeases = [];
if ($isAdmin) {
    $adminStats = [
        'listings' => (int) $pdo->query("SELECT COUNT(*) FROM properties WHERE status = 'available'")->fetchColumn(),
        'applications' => (int) $pdo->query("SELECT COUNT(*) FROM rental_applications WHERE status IN ('pending','in_review')")->fetchColumn(),
        'tenant_payments' => (int) $pdo->query("SELECT COUNT(*) FROM tenant_rent_payments WHERE status = 'pending'")->fetchColumn(),
        'overdue' => $currentUser['role'] === 'super_admin' ? (float) $pdo->query("SELECT COALESCE(SUM(amount),0) FROM landlord_invoices WHERE status = 'due' AND due_date < CURRENT_DATE")->fetchColumn() : 0,
        'overdue_count' => $currentUser['role'] === 'super_admin' ? (int) $pdo->query("SELECT COUNT(*) FROM landlord_invoices WHERE status = 'due' AND due_date < CURRENT_DATE")->fetchColumn() : 0,
    ];
    $recentApplications = $pdo->query("SELECT a.id, a.first_name, a.last_name, a.submitted_at, p.title AS property_title FROM rental_applications a JOIN properties p ON p.id = a.property_id ORDER BY a.submitted_at DESC LIMIT 5")->fetchAll();
    $pendingRentPayments = $pdo->query("SELECT tp.id, tp.amount, tp.currency_code, tp.payment_reference, tp.payment_method, tp.payment_period, tp.submitted_at, t.name AS tenant_name, p.title AS property_title, p.display_currency FROM tenant_rent_payments tp JOIN users t ON t.id = tp.tenant_user_id JOIN leases l ON l.id = tp.lease_id JOIN properties p ON p.id = l.property_id WHERE tp.status = 'pending' ORDER BY tp.submitted_at ASC LIMIT 5")->fetchAll();
    if ($currentUser['role'] === 'super_admin') {
        $recentUsers = $pdo->query("SELECT name, role, status, joined_at FROM users WHERE role <> 'super_admin' ORDER BY joined_at DESC LIMIT 5")->fetchAll();
        $overdueInvoices = $pdo->query("SELECT i.id, i.reference, i.amount, i.due_date, u.name AS landlord_name FROM landlord_invoices i JOIN users u ON u.id = i.landlord_id WHERE i.status = 'due' AND i.due_date < CURRENT_DATE ORDER BY i.due_date ASC LIMIT 5")->fetchAll();
        $upcomingInvoices = $pdo->query("SELECT i.reference, i.amount, i.due_date, u.name AS landlord_name FROM landlord_invoices i JOIN users u ON u.id = i.landlord_id WHERE i.status = 'due' AND i.due_date BETWEEN CURRENT_DATE AND DATE_ADD(CURRENT_DATE, INTERVAL 7 DAY) ORDER BY i.due_date ASC LIMIT 5")->fetchAll();
    }
}
if ($page === 'users' && $currentUser && $currentUser['role'] === 'super_admin') {
    $userRows = $pdo->query("SELECT u.id, u.name, u.email, u.role, u.status, u.joined_at, COUNT(DISTINCT p.id) AS property_count, COUNT(DISTINCT l.id) AS active_lease_count, GROUP_CONCAT(DISTINCT p.title ORDER BY p.title SEPARATOR ', ') AS property_names FROM users u LEFT JOIN properties p ON p.owner_id = u.id LEFT JOIN leases l ON (l.tenant_user_id = u.id OR l.landlord_user_id = u.id) AND l.status = 'active' GROUP BY u.id ORDER BY u.joined_at DESC")->fetchAll();
}
if ($page === 'billing' && $currentUser && $currentUser['role'] === 'super_admin') {
    $activeLandlords = $pdo->query("SELECT id, name, email FROM users WHERE role = 'landlord' AND status = 'active' ORDER BY name")->fetchAll();
    $invoiceTotals = [
        'collected' => (float) $pdo->query("SELECT COALESCE(SUM(amount),0) FROM landlord_payments WHERE received_at >= DATE_FORMAT(CURRENT_DATE, '%Y-%m-01')")->fetchColumn(),
        'overdue' => (float) $pdo->query("SELECT COALESCE(SUM(amount),0) FROM landlord_invoices WHERE status = 'due' AND due_date < CURRENT_DATE")->fetchColumn(),
        'upcoming' => (float) $pdo->query("SELECT COALESCE(SUM(amount),0) FROM landlord_invoices WHERE status = 'due' AND due_date BETWEEN CURRENT_DATE AND DATE_ADD(CURRENT_DATE, INTERVAL 7 DAY)")->fetchColumn(),
    ];
    $invoiceRows = $pdo->query("SELECT i.id, i.reference, i.amount, i.plan_name, i.due_date, i.status, i.paid_at, u.name AS landlord_name, u.email AS landlord_email, COUNT(DISTINCT CASE WHEN p.status = 'available' THEN p.id END) AS property_count, DATEDIFF(CURRENT_DATE, i.due_date) AS overdue_days, (SELECT GROUP_CONCAT(CONCAT(channel, ': ', status) ORDER BY created_at DESC SEPARATOR ', ') FROM billing_reminders br WHERE br.invoice_id = i.id) AS reminder_history FROM landlord_invoices i JOIN users u ON u.id = i.landlord_id LEFT JOIN properties p ON p.owner_id = u.id GROUP BY i.id ORDER BY i.due_date ASC")->fetchAll();
}
if ($page === 'operations' && $tab === 'applications' && $currentUser) {
    $applicationRows = $pdo->query("SELECT a.*, p.title AS property_title FROM rental_applications a JOIN properties p ON p.id = a.property_id ORDER BY a.submitted_at DESC")->fetchAll();
    $documentRows = $pdo->query('SELECT id, application_id, document_type, original_name FROM application_documents ORDER BY uploaded_at DESC')->fetchAll();
}
if ($page === 'operations' && $tab === 'payments' && $currentUser) {
    $tenantPaymentRows = $pdo->query("SELECT tp.id, tp.amount, tp.currency_code, tp.payment_reference, tp.payment_method, tp.payment_period, tp.status, tp.review_note, tp.submitted_at, t.name AS tenant_name, t.email AS tenant_email, p.title AS property_title, p.display_currency FROM tenant_rent_payments tp JOIN users t ON t.id = tp.tenant_user_id JOIN leases l ON l.id = tp.lease_id JOIN properties p ON p.id = l.property_id ORDER BY FIELD(tp.status, 'pending', 'confirmed', 'rejected'), tp.submitted_at DESC")->fetchAll();
    $activeTenantUsers = $pdo->query("SELECT id, name, email FROM users WHERE role = 'tenant' AND status = 'active' ORDER BY name")->fetchAll();
    $availableProperties = $pdo->query("SELECT id, title, monthly_rent, currency_code, display_currency, status FROM properties WHERE status IN ('available', 'reserved') ORDER BY title")->fetchAll();
}
if ($page === 'operations' && $tab === 'listings' && $currentUser) {
    $adminProperties = $pdo->query("SELECT p.*, u.name AS owner_name, (SELECT storage_path FROM property_photos ph WHERE ph.property_id = p.id AND ph.is_cover = 1 ORDER BY ph.id DESC LIMIT 1) AS cover_photo, (SELECT GROUP_CONCAT(CONCAT(ps.name, CASE WHEN ps.price = 0 THEN ' · Free' ELSE CONCAT(' · ', p.currency_code, ' ', FORMAT(ps.price, 2)) END) ORDER BY ps.name SEPARATOR ', ') FROM property_services ps WHERE ps.property_id = p.id) AS service_summary FROM properties p LEFT JOIN users u ON u.id = p.owner_id ORDER BY p.updated_at DESC")->fetchAll();
    $adminProperties = property_photo_galleries($pdo, $adminProperties);
}
if ($page === 'property-edit' && $currentUser) {
    $editSql = "SELECT p.*, EXISTS(SELECT 1 FROM leases l WHERE l.property_id = p.id AND l.status = 'active') AS has_active_lease, EXISTS(SELECT 1 FROM rental_applications a WHERE a.property_id = p.id AND a.status = 'approved') AS has_approved_application FROM properties p WHERE p.id = ?";
    if ($currentUser['role'] === 'landlord') {
        $editSql .= ' AND p.owner_id = ?';
    }
    $editQuery = $pdo->prepare($editSql);
    $editQuery->execute($currentUser['role'] === 'landlord' ? [$propertyId, (int) $currentUser['id']] : [$propertyId]);
    $editProperty = $editQuery->fetch() ?: null;
    if (!$editProperty) {
        http_response_code(404);
        exit('Property not found.');
    }
    $editPropertyServices = $pdo->prepare('SELECT name, price FROM property_services WHERE property_id = ? ORDER BY name');
    $editPropertyServices->execute([$propertyId]);
    $editPropertyServices = $editPropertyServices->fetchAll();
    if ($currentUser['role'] === 'landlord') {
        $activeLandlords = [];
    } else {
        $landlordChoices = $pdo->prepare("SELECT id, name, email FROM users WHERE role = 'landlord' AND (status = 'active' OR id = ?) ORDER BY name");
        $landlordChoices->execute([(int) ($editProperty['owner_id'] ?? 0)]);
        $activeLandlords = $landlordChoices->fetchAll();
    }
}
if ($page === 'landlord' && $currentUser && $currentUser['role'] === 'landlord') {
    $landlordProperties = $pdo->prepare("SELECT p.*, EXISTS(SELECT 1 FROM leases l WHERE l.property_id = p.id AND l.status = 'active') AS has_active_lease, (SELECT GROUP_CONCAT(CONCAT(ps.name, CASE WHEN ps.price = 0 THEN ' · Free' ELSE CONCAT(' · ', p.currency_code, ' ', FORMAT(ps.price, 2)) END) ORDER BY ps.name SEPARATOR ', ') FROM property_services ps WHERE ps.property_id = p.id) AS service_summary, (SELECT pc.original_name FROM property_contracts pc WHERE pc.property_id = p.id) AS contract_template_name, (SELECT COUNT(*) FROM property_photos ph WHERE ph.property_id = p.id) AS photo_count, (SELECT ph.storage_path FROM property_photos ph WHERE ph.property_id = p.id AND ph.is_cover = 1 ORDER BY ph.id DESC LIMIT 1) AS cover_photo FROM properties p WHERE p.owner_id = ? ORDER BY p.updated_at DESC");
    $landlordProperties->execute([(int) $currentUser['id']]);
    $landlordProperties = property_photo_galleries($pdo, $landlordProperties->fetchAll());
    $landlordInvoices = $pdo->prepare('SELECT reference, amount, due_date, status FROM landlord_invoices WHERE landlord_id = ? ORDER BY due_date DESC');
    $landlordInvoices->execute([(int) $currentUser['id']]);
    $landlordInvoices = $landlordInvoices->fetchAll();
    $landlordLeases = $pdo->prepare("SELECT l.id, l.tenant_user_id, l.monthly_rent, l.rent_currency, t.name AS tenant_name, t.email AS tenant_email, p.title AS property_title, p.display_currency, c.id AS contract_id, c.original_name AS contract_name FROM leases l JOIN users t ON t.id = l.tenant_user_id JOIN properties p ON p.id = l.property_id LEFT JOIN lease_contracts c ON c.lease_id = l.id WHERE l.landlord_user_id = ? AND l.status = 'active' ORDER BY l.start_date DESC");
    $landlordLeases->execute([(int) $currentUser['id']]);
    $landlordLeases = $landlordLeases->fetchAll();
    $landlordMaintenanceRows = $pdo->prepare("SELECT id, submitted_name, submitted_email, property_address, category, urgency, description, status, created_at FROM maintenance_requests WHERE assigned_landlord_id = ? ORDER BY FIELD(urgency, 'emergency', 'urgent', 'routine'), created_at DESC");
    $landlordMaintenanceRows->execute([(int) $currentUser['id']]);
    $landlordMaintenanceRows = $landlordMaintenanceRows->fetchAll();
    $landlordApplications = $pdo->prepare("SELECT a.id, a.first_name, a.last_name, a.email, a.phone, a.employment_status, a.income_source, a.monthly_income, a.submitted_at, a.status, p.title AS property_title FROM rental_applications a JOIN properties p ON p.id = a.property_id WHERE p.owner_id = ? ORDER BY a.submitted_at DESC");
    $landlordApplications->execute([(int) $currentUser['id']]);
    $landlordApplications = $landlordApplications->fetchAll();
} else {
    $landlordProperties = [];
    $landlordInvoices = [];
    $landlordApplications = [];
}
if ($selectedProperty) {
    $selectedServicesQuery = $pdo->prepare('SELECT name, price FROM property_services WHERE property_id = ? ORDER BY name');
    $selectedServicesQuery->execute([(int) $selectedProperty['id']]);
    $selectedPropertyServices = $selectedServicesQuery->fetchAll();
} else {
    $selectedPropertyServices = [];
}
if ($page === 'tenant-payments' && $currentUser && $currentUser['role'] === 'tenant') {
    $tenantLeases = $pdo->prepare("SELECT l.id, l.property_id, l.monthly_rent, l.rent_currency, l.start_date, p.title AS property_title, p.address AS property_address, p.display_currency, c.id AS contract_id, c.original_name AS contract_name FROM leases l JOIN properties p ON p.id = l.property_id LEFT JOIN lease_contracts c ON c.lease_id = l.id WHERE l.tenant_user_id = ? AND l.status = 'active' ORDER BY l.start_date DESC");
    $tenantLeases->execute([(int) $currentUser['id']]);
    $tenantLeases = $tenantLeases->fetchAll();
    $tenantPaymentBalances = $pdo->prepare('SELECT lease_id, status, SUM(amount) AS submitted_amount FROM tenant_rent_payments WHERE tenant_user_id = ? AND payment_period = DATE_FORMAT(CURRENT_DATE, "%Y-%m-01") GROUP BY lease_id, status');
    $tenantPaymentBalances->execute([(int) $currentUser['id']]);
    $tenantPaymentBalances = $tenantPaymentBalances->fetchAll();
    $tenantPaymentHistory = $pdo->prepare('SELECT tp.id, tp.amount, tp.currency_code, tp.payment_reference, tp.payment_method, tp.payment_period, tp.status, tp.review_note, tp.submitted_at, p.title AS property_title, p.display_currency FROM tenant_rent_payments tp JOIN leases l ON l.id = tp.lease_id JOIN properties p ON p.id = l.property_id WHERE tp.tenant_user_id = ? ORDER BY tp.submitted_at DESC LIMIT 50');
    $tenantPaymentHistory->execute([(int) $currentUser['id']]);
    $tenantPaymentHistory = $tenantPaymentHistory->fetchAll();
} else {
    $tenantLeases = [];
    $tenantPaymentBalances = [];
    $tenantPaymentHistory = [];
}
if ($page === 'support' && $currentUser && $currentUser['role'] === 'tenant') {
    $tenantMaintenanceLeases = $pdo->prepare("SELECT l.id, p.title, p.address FROM leases l JOIN properties p ON p.id = l.property_id WHERE l.tenant_user_id = ? AND l.status = 'active' ORDER BY p.title");
    $tenantMaintenanceLeases->execute([(int) $currentUser['id']]);
    $tenantMaintenanceLeases = $tenantMaintenanceLeases->fetchAll();
}

function property_card($property, $featured = false)
{
    global $exchangeRateSnapshot;
    $photos = $property['photos'] ?: ['assets/images/property-placeholder.svg'];
    ?>
    <article class="property-card" data-type="<?= h(strtolower($property['type'])) ?>" data-price="<?= h($property['price']) ?>">
        <a class="property-image property-card-gallery photo-gallery-grid" data-photo-count="<?= count($photos) ?>" href="<?= h(page_url('property', ['id' => $property['id']])) ?>">
            <?php foreach ($photos as $photoIndex => $photo): ?><span class="photo-gallery-item"><img src="<?= h($photo) ?>" alt="<?= h($property['name']) ?> photo <?= $photoIndex + 1 ?> of <?= count($photos) ?>" <?= $photoIndex === 0 ? 'fetchpriority="high"' : 'loading="lazy"' ?>></span><?php endforeach; ?>
            <?php if ($featured): ?><span class="image-label">Available now</span><?php endif; ?>
        </a>
        <div class="property-info">
            <div class="property-heading">
                <div><p class="eyebrow"><?= h($property['location']) ?></p><h3><?= h($property['name']) ?></h3></div>
                <strong><?= currency_amount_markup((float) $property['price'], $property['currency_code'], $property['display_currency'], $exchangeRateSnapshot) ?><small>/mo</small></strong>
            </div>
            <div class="property-meta"><span><?= h($property['beds']) ?> beds</span><span><?= h($property['baths']) ?> baths</span><span><?= h($property['area']) ?> sq ft</span></div>
            <a class="text-link" href="<?= h(page_url('property', ['id' => $property['id']])) ?>">View details <span>↗</span></a>
        </div>
    </article>
    <?php
}

function property_photo_galleries(PDO $pdo, array $properties): array
{
    if (!$properties) {
        return [];
    }

    $propertyIds = array_values(array_unique(array_map(function ($property) {
        return (int) $property['id'];
    }, $properties)));
    $placeholders = implode(',', array_fill(0, count($propertyIds), '?'));
    $statement = $pdo->prepare('SELECT property_id, storage_path FROM property_photos WHERE property_id IN (' . $placeholders . ') ORDER BY property_id, is_cover DESC, id ASC');
    $statement->execute($propertyIds);
    $photosByProperty = [];
    foreach ($statement->fetchAll() as $photo) {
        $photosByProperty[(int) $photo['property_id']][] = $photo['storage_path'];
    }

    foreach ($properties as &$property) {
        $fallbackPhoto = $property['image'] ?? ($property['cover_photo'] ?? 'assets/images/property-placeholder.svg');
        $property['photos'] = $photosByProperty[(int) $property['id']] ?? [$fallbackPhoto];
    }
    unset($property);

    return $properties;
}

function render_property_services_editor(array $services, string $currency): void
{
    $serviceRows = $services ?: [['name' => '', 'price' => 0]];
    ?>
    <fieldset class="property-services-editor" data-property-services>
        <legend>Services available</legend>
        <p>Add optional services and set a fee for paid services.</p>
        <div class="property-service-list" data-service-list>
            <?php foreach ($serviceRows as $service): $isPaid = (float) $service['price'] > 0; ?>
                <div class="property-service-row" data-service-row>
                    <label>Service name<input name="service_name[]" maxlength="120" value="<?= h($service['name']) ?>" placeholder="e.g. Laundry"></label>
                    <label>Pricing<select name="service_price_type[]" data-service-price-type><option value="free" <?= $isPaid ? '' : 'selected' ?>>Free</option><option value="paid" <?= $isPaid ? 'selected' : '' ?>>Paid</option></select></label>
                    <label class="service-price-field" data-service-fee <?= $isPaid ? '' : 'hidden' ?>>Fee (<span data-service-currency><?= h($currency) ?></span>)<input name="service_price[]" type="number" min="0.01" step="0.01" value="<?= $isPaid ? h($service['price']) : '' ?>" placeholder="0.00" <?= $isPaid ? 'required' : '' ?>></label>
                    <button class="row-menu" type="button" data-remove-property-service aria-label="Remove service">×</button>
                </div>
            <?php endforeach; ?>
        </div>
        <button class="small-action" type="button" data-add-property-service>＋ Add service</button>
    </fieldset>
    <?php
}

function currency_amount_markup(float $amount, string $sourceCurrency, string $displayCurrency, array $snapshot): string
{
    $sourceCurrency = strtoupper($sourceCurrency);
    $displayCurrency = strtoupper($displayCurrency);
    $markup = '<span class="currency-original">' . h($sourceCurrency) . ' ' . number_format($amount, 2) . '</span>';
    if ($sourceCurrency === $displayCurrency) {
        return $markup;
    }
    $estimate = convert_currency($amount, $sourceCurrency, $displayCurrency, $snapshot);
    if ($estimate === null) {
        return $markup . '<small class="currency-estimate-unavailable">Conversion unavailable</small>';
    }
    $updatedAt = !empty($snapshot['fetched_at']) ? ' · ' . gmdate('M j, Y', strtotime($snapshot['fetched_at'] . ' UTC')) . ' UTC' : '';
    $staleLabel = !empty($snapshot['stale']) ? ' cached' : '';
    return $markup . '<small class="currency-estimate">≈ ' . h($displayCurrency) . ' ' . number_format($estimate, 2) . ' estimate' . $staleLabel . $updatedAt . ' · rates by <a href="https://www.exchangerate-api.com" target="_blank" rel="noopener">ExchangeRate-API</a></small>';
}

function render_currency_select(string $name, string $selected): void
{
    global $currencyOptions;
    ?>
    <select name="<?= h($name) ?>" required><?php foreach ($currencyOptions as $code): ?><option value="<?= h($code) ?>" <?= $selected === $code ? 'selected' : '' ?>><?= h($code) ?></option><?php endforeach; ?></select>
    <?php
}

function currency_rate_note(array $snapshot): string
{
    if (empty($snapshot['available'])) {
        return 'Exchange-rate estimates are currently unavailable. Original prices remain visible.';
    }
    $updatedAt = !empty($snapshot['fetched_at']) ? gmdate('M j, Y H:i', strtotime($snapshot['fetched_at'] . ' UTC')) . ' UTC' : 'unknown time';
    return 'Indicative daily exchange rate as of ' . $updatedAt . '. Rates by ExchangeRate-API.';
}

function render_property_editor_form(?array $property, array $services, bool $isLandlord, array $landlords = []): void
{
    global $exchangeRateSnapshot, $propertyTypeOptions;
    $isNew = $property === null;
    $property = $property ?: [
        'id' => 0,
        'owner_id' => 0,
        'title' => '',
        'property_type' => 'house',
        'status' => 'draft',
        'monthly_rent' => '',
        'currency_code' => 'KES',
        'display_currency' => 'KES',
        'bedrooms' => 0,
        'bathrooms' => 0,
        'area_sqft' => 0,
        'address' => '',
        'neighborhood' => '',
        'city' => 'Nairobi',
        'availability_date' => '',
        'latitude' => '',
        'longitude' => '',
        'description' => '',
        'has_active_lease' => 0,
    ];
    $knownTypes = ['house' => 'House', 'apartment' => 'Apartment', 'townhouse' => 'Townhouse', 'studio' => 'Studio'];
    $typeSelection = isset($knownTypes[$property['property_type']])
        ? $property['property_type']
        : (in_array($property['property_type'], $propertyTypeOptions, true) ? $property['property_type'] : 'other');
    ?>
    <form class="property-editor server-form" method="post" enctype="multipart/form-data" action="<?= h(page_url($isNew || $isLandlord ? 'landlord' : 'property-edit', $isNew ? [] : ['id' => $property['id']])) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_property">
        <input type="hidden" name="id" value="<?= h($property['id']) ?>">
        <div class="input-grid">
            <label>Listing title<input name="title" maxlength="180" required value="<?= h($property['title']) ?>"></label>
            <?php if (!$isLandlord): ?>
                <label>Landlord<select name="owner_id" required><?php foreach ($landlords as $landlord): ?><option value="<?= h($landlord['id']) ?>" <?= (int) $property['owner_id'] === (int) $landlord['id'] ? 'selected' : '' ?>><?= h($landlord['name']) ?> · <?= h($landlord['email']) ?></option><?php endforeach; ?></select></label>
            <?php endif; ?>
            <label>Property type<select name="type" required data-property-type-select><?php foreach ($knownTypes as $typeValue => $typeLabel): ?><option value="<?= h($typeValue) ?>" <?= $typeSelection === $typeValue ? 'selected' : '' ?>><?= h($typeLabel) ?></option><?php endforeach; ?><?php foreach ($propertyTypeOptions as $customType): ?><option value="<?= h($customType) ?>" <?= $typeSelection === $customType ? 'selected' : '' ?>><?= h($customType) ?></option><?php endforeach; ?><option value="other" <?= $typeSelection === 'other' ? 'selected' : '' ?>>Other</option></select></label>
            <label class="custom-property-type" data-property-type-other <?= $typeSelection === 'other' ? '' : 'hidden' ?>>Add a property type<input name="type_details" maxlength="80" value="<?= $typeSelection === 'other' ? h($property['property_type']) : '' ?>" <?= $typeSelection === 'other' ? 'required' : '' ?>><small>This option will be saved for future listings.</small></label>
            <?php if (!empty($property['has_active_lease'])): ?>
                <label>Listing status<input value="Rented — active tenancy" disabled><input type="hidden" name="status" value="rented"></label>
            <?php elseif (!empty($property['has_approved_application']) || ($isLandlord && $property['status'] === 'reserved')): ?>
                <label>Listing status<input value="Reserved — approved application" disabled><input type="hidden" name="status" value="reserved"></label>
            <?php else: ?>
                <label>Status<select name="status"><?php foreach (($isLandlord ? ['draft', 'available', 'hidden'] : ['draft', 'available', 'reserved', 'rented', 'hidden']) as $statusValue): ?><option value="<?= h($statusValue) ?>" <?= $property['status'] === $statusValue ? 'selected' : '' ?>><?= h(ucfirst($statusValue)) ?></option><?php endforeach; ?></select></label>
            <?php endif; ?>
            <label>Monthly rent<input name="rent" type="number" step="0.01" min="1" required value="<?= h($property['monthly_rent']) ?>"></label>
            <label>Rent currency<?php render_currency_select('currency_code', $property['currency_code']); ?></label>
            <label>Suggested display currency<?php render_currency_select('display_currency', $property['display_currency']); ?></label>
            <label>Bedrooms<input name="bedrooms" type="number" min="0" value="<?= h($property['bedrooms']) ?>"></label>
            <label>Bathrooms<input name="bathrooms" type="number" min="0" value="<?= h($property['bathrooms']) ?>"></label>
            <label>Area (sq ft)<input name="area_sqft" type="number" min="0" value="<?= h($property['area_sqft']) ?>"></label>
            <label>Street address<input name="address" required value="<?= h($property['address']) ?>"></label>
            <label>Neighborhood<input name="neighborhood" required value="<?= h($property['neighborhood']) ?>"></label>
            <label>City<input name="city" required value="<?= h($property['city']) ?>"></label>
            <label>Available from<input name="availability_date" type="date" value="<?= h($property['availability_date'] ?? '') ?>"></label>
            <label>Latitude<input name="latitude" type="number" step="any" value="<?= h($property['latitude'] ?? '') ?>"></label>
            <label>Longitude<input name="longitude" type="number" step="any" value="<?= h($property['longitude'] ?? '') ?>"></label>
            <div class="location-picker"><button class="small-action" type="button" data-use-current-location>Use my current location</button><small>Location access needs browser permission and HTTPS (or localhost).</small></div>
            <label>Cover photo<input name="property_photo" type="file" accept="image/jpeg,image/png,image/webp"><small>Optional. JPG, PNG, or WebP up to 10 MB.</small></label>
        </div>
        <label>Description<textarea name="description" rows="5"><?= h($property['description']) ?></textarea></label>
        <?php render_property_services_editor($services, $property['currency_code']); ?>
        <div class="form-actions"><span><?= $isNew ? 'Your property is assigned to your landlord account.' : 'Changes are saved to the database.' ?></span><button class="button button-dark" type="submit"><?= $isNew ? 'Save property' : 'Update property' ?> <span>↗</span></button></div>
    </form>
    <?php
}

function map_marker(array $property): ?array
{
    global $exchangeRateSnapshot;

    if ($property['latitude'] === null || $property['longitude'] === null) {
        return null;
    }

    $displayCurrency = (string) ($property['display_currency'] ?? $property['currency_code']);
    $convertedPrice = convert_currency((float) $property['price'], (string) $property['currency_code'], $displayCurrency, $exchangeRateSnapshot);

    return [
        'id' => (int) $property['id'],
        'title' => (string) $property['name'],
        'price' => $convertedPrice ?? (float) $property['price'],
        'currency' => $convertedPrice === null ? (string) $property['currency_code'] : $displayCurrency,
        'latitude' => (float) $property['latitude'],
        'longitude' => (float) $property['longitude'],
    ];
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f6f5f0">
    <title><?= $isAdmin ? 'Admin workspace' : ($page === 'landlord-property' && $landlordProperty ? h($landlordProperty['title']) . ' · Owner view' : 'Haven & Key — Find a place to call home') ?></title>
    <?php if (in_array($page, ['rentals', 'property'], true)): ?><link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin=""><?php endif; ?>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/style.css">
    <link rel="stylesheet" href="assets/css/views.css?v=<?= h((string) filemtime(__DIR__ . '/assets/css/views.css')) ?>">
</head>
<body class="<?= $isAdmin ? 'admin-body' : '' ?>">
<?php if (!$isAdmin): ?>
    <header class="site-header">
        <a class="brand" href="<?= h(page_url('home')) ?>" aria-label="Haven and Key home"><span class="brand-mark">h<span>·</span></span><span>haven<span class="brand-and">&</span>key</span></a>
        <button class="mobile-menu-toggle" type="button" aria-label="Open navigation" aria-expanded="false">☰</button>
        <nav class="main-nav" aria-label="<?= $isLandlordWorkspace ? 'Landlord workspace navigation' : 'Main navigation' ?>">
            <?php if ($isLandlordWorkspace): ?><a href="<?= h(page_url('landlord')) ?>">Properties</a><a href="<?= h(page_url('landlord')) ?>#applications">Applications</a><a href="<?= h(page_url('landlord')) ?>#contracts">Lease contracts</a><a href="<?= h(page_url('landlord')) ?>#landlord-maintenance">Maintenance</a>
            <?php else: ?><a class="<?= $page === 'rentals' ? 'active' : '' ?>" href="<?= h(page_url('rentals')) ?>">Rentals</a><a class="<?= $page === 'landlords' ? 'active' : '' ?>" href="<?= h(page_url('landlords')) ?>">For landlords</a><a class="<?= $page === 'support' ? 'active' : '' ?>" href="<?= h(page_url('support')) ?>">Tenant support</a><a class="<?= $page === 'about' ? 'active' : '' ?>" href="<?= h(page_url('about')) ?>">About</a><?php endif; ?>
        </nav>
        <div class="header-actions"><?php if ($currentUser): ?><a class="login-link user-notification-link" href="<?= h(page_url('notifications')) ?>">Notifications<?php if ($notificationUnreadCount > 0): ?> <span><?= h($notificationUnreadCount) ?></span><?php endif; ?></a><a class="login-link" href="<?= h(page_url(in_array($currentUser['role'], ['super_admin', 'staff'], true) ? 'admin' : ($currentUser['role'] === 'landlord' ? 'landlord' : ($currentUser['role'] === 'tenant' ? 'tenant-payments' : 'support')))) ?>"><?= in_array($currentUser['role'], ['super_admin', 'staff'], true) ? 'Dashboard' : 'My account' ?></a><form method="post" action="<?= h(page_url('home')) ?>" class="inline-form" onsubmit="return confirm('Log out of your account?')"><?= csrf_field() ?><input type="hidden" name="action" value="logout"><button class="login-link" type="submit">Log out</button></form><?php else: ?><a class="login-link" href="<?= h(page_url('login')) ?>">Login / Register</a><?php endif; ?><a class="button button-dark button-small" href="<?= h(page_url($currentUser && $currentUser['role'] === 'landlord' ? 'landlord' : 'rentals')) ?>"><?= $currentUser && $currentUser['role'] === 'landlord' ? 'Landlord workspace' : 'Find a home' ?> <span>↗</span></a></div>
    </header>
<?php else: ?>
    <div class="admin-shell">
        <aside class="admin-sidebar">
            <a class="brand admin-brand" href="<?= h(page_url('admin')) ?>"><span class="brand-mark">h<span>·</span></span><span>haven<span class="brand-and">&</span>key</span></a>
            <div class="sidebar-label">WORKSPACE</div>
            <nav class="side-nav">
                <a class="<?= $page === 'admin' ? 'selected' : '' ?>" href="<?= h(page_url('admin')) ?>"><span>◫</span> Overview</a>
                <a class="<?= $page === 'notifications' ? 'selected' : '' ?>" href="<?= h(page_url('notifications')) ?>"><span>♧</span> Notifications<?php if ($notificationUnreadCount > 0): ?> <b class="sidebar-unread-count"><?= h($notificationUnreadCount) ?></b><?php endif; ?></a>
                <?php if ($currentUser['role'] === 'super_admin'): ?><a class="<?= $page === 'users' ? 'selected' : '' ?>" href="<?= h(page_url('users')) ?>"><span>♙</span> Users</a>
                <a class="<?= $page === 'billing' ? 'selected' : '' ?>" href="<?= h(page_url('billing')) ?>"><span>＄</span> Landlord billing</a><?php endif; ?>
                <a class="<?= $page === 'operations' && $tab === 'listings' ? 'selected' : '' ?>" href="<?= h(page_url('operations', ['tab' => 'listings'])) ?>"><span>⌂</span> Properties</a>
                <a class="<?= $page === 'operations' && $tab === 'applications' ? 'selected' : '' ?>" href="<?= h(page_url('operations', ['tab' => 'applications'])) ?>"><span>▤</span> Applications</a>
                <a class="<?= $page === 'operations' && $tab === 'payments' ? 'selected' : '' ?>" href="<?= h(page_url('operations', ['tab' => 'payments'])) ?>"><span>＄</span> Rent payments</a>
            </nav>
            <div class="sidebar-bottom">
                <a href="<?= h(page_url('home')) ?>"><span>↗</span> View public website</a>
                <div class="admin-user"><div class="avatar"><?= h(strtoupper(substr($currentUser['name'], 0, 2))) ?></div><div><strong><?= h($currentUser['name']) ?></strong><small><?= h(ucwords(str_replace('_', ' ', $currentUser['role']))) ?></small></div></div>
                <form method="post" action="<?= h(page_url('login')) ?>" class="sidebar-logout" onsubmit="return confirm('Log out of your account?')"><?= csrf_field() ?><input type="hidden" name="action" value="logout"><button type="submit">Log out</button></form>
            </div>
        </aside>
        <main class="admin-main">
            <div class="admin-topbar"><div class="breadcrumb">Workspace <span>/</span> <?= h(ucwords(str_replace('-', ' ', $page === 'admin' ? 'overview' : ($page === 'operations' ? $tab : $page)))) ?></div><div class="topbar-actions"><details class="notification-menu"><summary class="icon-button notification-button" aria-label="Workspace alerts"><span aria-hidden="true">♧</span><?php $notificationCount = $adminStats ? $adminStats['applications'] + $adminStats['tenant_payments'] + $adminStats['overdue_count'] : 0; ?><?php if ($notificationCount > 0): ?><b><?= h($notificationCount) ?></b><?php endif; ?></summary><div class="notification-popover"><strong>Workspace alerts</strong><?php if ($adminStats && $adminStats['applications'] > 0): ?><a href="<?= h(page_url('operations', ['tab' => 'applications'])) ?>"><?= h($adminStats['applications']) ?> rental applications need review</a><?php endif; ?><?php if ($adminStats && $adminStats['tenant_payments'] > 0): ?><a href="<?= h(page_url('operations', ['tab' => 'payments'])) ?>"><?= h($adminStats['tenant_payments']) ?> tenant payments need review</a><?php endif; ?><?php if ($adminStats && $adminStats['overdue_count'] > 0): ?><a href="<?= h(page_url('billing')) ?>"><?= h($adminStats['overdue_count']) ?> landlord invoices are overdue</a><?php endif; ?><?php if (!$notificationCount): ?><span>You’re all caught up.</span><?php endif; ?></div></details><a class="inbox-topbar-link" href="<?= h(page_url('notifications')) ?>">Inbox<?php if ($notificationUnreadCount > 0): ?><b><?= h($notificationUnreadCount) ?></b><?php endif; ?></a><div class="admin-user topbar-profile"><div class="avatar"><?= h(strtoupper(substr($currentUser['name'], 0, 2))) ?></div><div><strong><?= h($currentUser['name']) ?></strong><small><?= h(ucwords(str_replace('_', ' ', $currentUser['role']))) ?></small></div></div></div></div>
<?php endif; ?>
<?php if ($flashMessage): ?><div class="flash-message flash-<?= h($flashMessage['kind']) ?>" role="status"><?= h($flashMessage['message']) ?></div><?php endif; ?>

<?php if ($page === 'setup'): ?>
    <main class="form-page auth-page"><p class="eyebrow">SECURE WORKSPACE SETUP</p><h1>Create your <em>Super Admin.</em></h1><p class="auth-copy">This first account controls the system. Choose a strong password and keep it private.</p><form class="contact-form server-form" method="post" action="<?= h(page_url('setup')) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="setup_admin"><label>Full name<input name="name" required autocomplete="name"></label><label>Email address<input name="email" type="email" required autocomplete="email"></label><label>Password<input name="password" type="password" minlength="12" required autocomplete="new-password"><small>At least 12 characters</small></label><button class="button button-dark" type="submit">Create admin account</button></form></main>
<?php elseif ($page === 'login'): ?>
    <main class="form-page auth-page"><p class="eyebrow"><?= $authRole === 'landlord' ? 'LANDLORD ACCOUNT' : 'HAVEN & KEY ACCOUNT' ?></p><h1>Welcome <em>back.</em></h1><p class="auth-copy"><?= $authRole === 'landlord' ? 'Sign in to manage your properties and invoices.' : 'Choose your account type, then sign in.' ?></p><form class="contact-form server-form" method="post" action="<?= h(page_url('login')) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="login"><label>Account type<select name="role" required><option value="tenant" <?= $authRole === 'tenant' ? 'selected' : '' ?>>Tenant</option><option value="landlord" <?= $authRole === 'landlord' ? 'selected' : '' ?>>Landlord</option><option value="admin" <?= $authRole === 'admin' ? 'selected' : '' ?>>Admin / Staff</option></select></label><label>Email address<input name="email" type="email" required autocomplete="username"></label><label>Password<input name="password" type="password" required autocomplete="current-password"></label><button class="button button-dark" type="submit">Sign in <span>↗</span></button></form><p class="auth-copy">Need an account? <a class="text-link" href="<?= h(page_url('register', $authRole ? ['role' => $authRole] : [])) ?>">Register<?= $authRole === 'landlord' ? ' as a landlord' : ' as a tenant or landlord' ?></a></p></main>
<?php elseif ($page === 'register'): ?>
    <main class="form-page auth-page"><p class="eyebrow"><?= $authRole === 'landlord' ? 'LANDLORD REGISTRATION' : 'CREATE AN ACCOUNT' ?></p><h1><?= $authRole === 'landlord' ? 'Manage your property <em>with us.</em>' : 'Make yourself <em>at home.</em>' ?></h1><p class="auth-copy"><?= $authRole === 'landlord' ? 'Create a landlord account to access your properties and billing. Landlord accounts are reviewed before sign-in.' : 'Choose how you’ll use Haven & Key. Landlord accounts are reviewed before sign-in.' ?></p><form class="contact-form server-form" method="post" action="<?= h(page_url('register')) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="register_account"><label>Account type<select name="role" required><option value="tenant" <?= $authRole === 'tenant' ? 'selected' : '' ?>>Tenant</option><option value="landlord" <?= $authRole === 'landlord' ? 'selected' : '' ?>>Landlord</option><option value="admin" <?= $setupRequired ? '' : 'disabled' ?>>Admin<?= $setupRequired ? ' (initial setup)' : ' (registration closed)' ?></option></select></label><label>Full name<input name="name" required autocomplete="name"></label><label>Email address<input name="email" type="email" required autocomplete="email"></label><label>Password<input name="password" type="password" minlength="12" required autocomplete="new-password"><small>At least 12 characters</small></label><?php if (!$setupRequired): ?><p class="auth-copy">Admin self-registration closes after initial setup. Super Admins can create staff accounts from User Management.</p><?php endif; ?><button class="button button-dark" type="submit"><?= $authRole === 'landlord' ? 'Register landlord account' : 'Create account' ?></button></form><p class="auth-copy">Already registered? <a class="text-link" href="<?= h(page_url('login', $authRole ? ['role' => $authRole] : [])) ?>">Sign in</a></p></main>
<?php elseif ($page === 'notifications'): ?>
    <main class="page-wrap notification-center">
        <div class="page-intro"><p class="eyebrow">YOUR ACCOUNT</p><h1>Updates and <em>messages.</em></h1><p>Important changes and messages for your account, with the sender and time clearly identified.</p></div>
        <?php if (in_array($currentUser['role'], ['super_admin', 'staff', 'landlord'], true)): ?>
            <section class="notification-compose"><div class="notification-section-heading"><div><p class="eyebrow">SHARE AN UPDATE</p><h2>Send a message</h2></div><span class="notification-role-note"><?= $currentUser['role'] === 'landlord' ? 'Your active lease tenants' : 'Active user accounts' ?></span></div>
                <form class="server-form notification-compose-form" data-notification-form method="post" action="<?= h(page_url('notifications')) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="send_notification">
                    <label>Send to<select name="recipient_scope" data-notification-scope required><?php if ($currentUser['role'] === 'landlord'): ?><option value="all">All tenants linked to my active leases</option><option value="selected">Selected linked tenants</option><?php else: ?><option value="all">All active users</option><option value="role">A user role</option><option value="selected">Selected users</option><?php endif; ?></select></label>
                    <?php if ($currentUser['role'] !== 'landlord'): ?><label data-notification-role-field>Recipient role<select name="recipient_role"><option value="tenant">Tenants</option><option value="landlord">Landlords</option><option value="staff">Staff</option><option value="super_admin">Super Admins</option><option value="applicant">Applicants</option></select></label><?php endif; ?>
                    <label data-notification-users-field>Choose recipients <small>Hold Ctrl (Windows) or Command (Mac) to select several.</small><select name="recipient_ids[]" multiple size="5"><?php foreach ($messageRecipientUsers as $recipient): ?><option value="<?= h($recipient['id']) ?>"><?= h($recipient['name']) ?> · <?= h($recipient['email']) ?><?= isset($recipient['role']) ? ' · ' . h(ucwords(str_replace('_', ' ', $recipient['role']))) : '' ?></option><?php endforeach; ?></select></label>
                    <label>Message title<input name="title" maxlength="180" required></label><label>Message<textarea name="body" rows="4" maxlength="4000" required></textarea></label><button class="button button-dark" type="submit">Send update <span>↗</span></button>
                </form>
            </section>
        <?php endif; ?>
        <section class="notification-inbox"><div class="notification-section-heading"><div><p class="eyebrow">INBOX</p><h2>Your notifications</h2></div><?php if ($notificationUnreadCount > 0): ?><form method="post" action="<?= h(page_url('notifications')) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="mark_all_notifications_read"><button class="small-action" type="submit">Mark all read (<?= h($notificationUnreadCount) ?>)</button></form><?php endif; ?></div>
            <?php foreach ($notificationRows as $notification): ?><article class="notification-card <?= $notification['read_at'] === null ? 'is-unread' : '' ?>"><div class="notification-card-top"><div><span class="notification-kind"><?= $notification['notification_type'] === 'announcement' ? 'MESSAGE' : 'UPDATE' ?></span><h3><?= h($notification['title']) ?></h3></div><?php if ($notification['read_at'] === null): ?><form method="post" action="<?= h(page_url('notifications')) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="mark_notification_read"><input type="hidden" name="id" value="<?= h($notification['id']) ?>"><button class="small-action" type="submit">Mark read</button></form><?php else: ?><span class="notification-read-label">Read</span><?php endif; ?></div><p class="notification-message"><?= nl2br(h($notification['body'])) ?></p><div class="notification-attribution"><span>From <strong><?= h($notification['sender_name']) ?></strong><small><?= h(ucwords(str_replace('_', ' ', $notification['sender_role']))) ?></small></span><time datetime="<?= h(date(DATE_ATOM, strtotime($notification['created_at']))) ?>"><?= h(date('M j, Y · g:i A', strtotime($notification['created_at']))) ?></time></div></article><?php endforeach; ?>
            <?php if (!$notificationRows): ?><div class="notification-empty"><span>♧</span><h3>You’re all caught up.</h3><p>Important updates for your account will appear here.</p></div><?php endif; ?>
        </section>
    </main>
<?php elseif ($page === 'property-edit' && $currentUser['role'] === 'landlord'): ?>
    <main class="page-wrap landlord-edit-page"><div class="page-intro"><p class="eyebrow">LANDLORD WORKSPACE</p><h1>Edit your <em>property.</em></h1><p>Update the listing, map location, and services offered.</p></div><a class="back-link" href="<?= h(page_url('landlord')) ?>">← Back to your properties</a><?php render_property_editor_form($editProperty, $editPropertyServices, true); ?></main>
<?php elseif ($page === 'property-edit'): ?>
    <section class="admin-content"><div class="admin-heading"><div><p class="eyebrow">PROPERTY OPERATIONS</p><h1>Edit property details</h1><p>Changes here update the saved listing for the landlord and the public rental page.</p></div><a class="button button-outline" href="<?= h(page_url('operations', ['tab' => 'listings'])) ?>">← Back to listings</a></div><?php render_property_editor_form($editProperty, $editPropertyServices, false, $activeLandlords); ?></section>
<?php elseif (!$isAdmin && $page === 'home'): ?>
    <main>
        <section class="hero">
            <div class="hero-copy"><span class="eyebrow hero-eyebrow"><i></i> A better way to rent</span><h1>Find a place<br>to <em>feel at home.</em></h1><p>Thoughtful homes, honest advice, and a team that makes moving feel a little easier.</p><a class="hero-link" href="<?= h(page_url('rentals')) ?>">Explore available homes <span>↗</span></a></div>
            <div class="hero-photo"><div class="hero-photo-caption"><span>01 / 04</span><span>Made for living</span></div><div class="photo-badge"><span>⌂</span><div><strong>Good places.<br>Good people.</strong><small>Find your next chapter</small></div></div></div>
            <form class="search-panel" action="" method="get">
                <input type="hidden" name="page" value="rentals">
                <input type="hidden" name="currency" value="KES">
                <label><span>Where</span><input name="location" placeholder="City, neighborhood..." value="<?= h($_GET['location'] ?? '') ?>"></label>
                <label><span>Home type</span><select name="type" data-home-type-select>
                    <option value="">Any type</option>
                    <option value="house" <?= $typeFilter === 'house' ? 'selected' : '' ?>>House</option>
                    <option value="apartment" <?= $typeFilter === 'apartment' ? 'selected' : '' ?>>Apartment</option>
                    <option value="townhouse" <?= $typeFilter === 'townhouse' ? 'selected' : '' ?>>Townhouse</option>
                    <option value="studio" <?= $typeFilter === 'studio' ? 'selected' : '' ?>>Studio</option>
                    <?php foreach ($propertyTypeOptions as $customType): ?><option value="<?= h(strtolower($customType)) ?>" <?= $typeFilter === strtolower($customType) ? 'selected' : '' ?>><?= h($customType) ?></option><?php endforeach; ?>
                    <option value="other" <?= $typeFilter === 'other' ? 'selected' : '' ?>>Other</option>
                </select></label>
                <label data-home-type-other <?= $typeFilter === 'other' ? '' : 'hidden' ?>><span>Specify home type</span><input name="type_other" maxlength="80" placeholder="e.g. bungalow" value="<?= h($typeOtherFilter) ?>"><small>Filters existing listings by type.</small></label>
                <label><span>Monthly budget (KES)</span><select name="budget"><option value="">Any budget</option><option value="50000">Up to KES 50,000</option><option value="100000">Up to KES 100,000</option></select></label>
                <button class="button button-dark" type="submit">Search homes <span>↗</span></button>
            </form>
        </section>
        <section class="audience-strip"><a href="<?= h(page_url('rentals')) ?>"><span class="audience-icon">⌂</span><span><strong>Find a rental</strong><small>Places to live well</small></span><b>↗</b></a><a href="<?= h(page_url('landlords')) ?>"><span class="audience-icon">↗</span><span><strong>List your property</strong><small>Let us take care of it</small></span><b>↗</b></a><a href="<?= h(page_url('support')) ?>"><span class="audience-icon">♡</span><span><strong>Tenant support</strong><small>Here when you need us</small></span><b>↗</b></a></section>
        <section class="section featured-section"><div class="section-heading"><div><p class="eyebrow">A few good finds</p><h2>Homes worth <em>coming home to.</em></h2></div><a class="text-link" href="<?= h(page_url('rentals')) ?>">See all homes <span>↗</span></a></div><div class="property-grid"><?php foreach (array_slice($properties, 0, 3) as $property) { property_card($property, true); } ?><?php if (!$properties): ?><p class="empty-results">New homes are being added. Check back soon or contact our team.</p><?php endif; ?></div></section>
        <section class="trust-section"><div><p class="eyebrow">More than a move</p><h2>Renting should feel <em>human.</em></h2><p>We bring thoughtful service and local knowledge to every step, from your first viewing to the day you unpack.</p><a class="text-link" href="<?= h(page_url('about')) ?>">Get to know us <span>↗</span></a></div><div class="trust-stats"><div><strong><?= number_format(count($properties)) ?></strong><small>homes currently available</small></div><div><strong><?= number_format($landlordCount) ?></strong><small>local property owners</small></div><blockquote>Thoughtful guidance at every step — from finding a home to settling in.</blockquote></div></section>
    </main>
<?php elseif (!$isAdmin && $page === 'rentals'): ?>
    <main class="page-wrap">
        <div class="page-intro"><p class="eyebrow">Find your place</p><h1>Homes for the way <em>you live.</em></h1><p>Good spaces, thoughtfully managed. Find a place to settle in.</p></div>
        <nav class="listing-categories" aria-label="Property categories"><?php $listingCategories = ['' => 'All homes', 'house' => 'Houses', 'apartment' => 'Apartments', 'other' => 'Other homes']; foreach ($propertyTypeOptions as $customType) { $listingCategories[strtolower($customType)] = $customType; } foreach ($listingCategories as $category => $label): ?><a class="<?= $typeFilter === $category ? 'active' : '' ?>" href="<?= h(page_url('rentals', ['location' => $locationFilter, 'type' => $category, 'min_rent' => $minRentFilter, 'max_rent' => $maxRentFilter, 'bedrooms' => $bedroomsFilter, 'currency' => $filterCurrency])) ?>"><?= h($label) ?></a><?php endforeach; ?></nav>
        <form class="listing-toolbar" method="get"><input type="hidden" name="page" value="rentals"><input type="hidden" name="type" value="<?= h($typeFilter) ?>"><input type="hidden" name="type_other" value="<?= h($typeOtherFilter) ?>"><label class="search-input"><span>⌕</span><input name="location" value="<?= h($locationFilter) ?>" placeholder="Search a neighborhood"></label><input class="rent-range-input" name="min_rent" type="number" min="0" placeholder="Min rent" value="<?= $minRentFilter ?: '' ?>" aria-label="Minimum monthly rent"><input class="rent-range-input" name="max_rent" type="number" min="0" placeholder="Max rent" value="<?= $maxRentFilter ?: '' ?>" aria-label="Maximum monthly rent"><select name="currency" aria-label="Budget currency"><?php foreach ($currencyOptions as $currency): ?><option value="<?= h($currency) ?>" <?= $filterCurrency === $currency ? 'selected' : '' ?>><?= h($currency) ?></option><?php endforeach; ?></select><select name="bedrooms"><option value="0">Any bedrooms</option><?php foreach ([1, 2, 3, 4] as $bedroomCount): ?><option value="<?= $bedroomCount ?>" <?= $bedroomsFilter === $bedroomCount ? 'selected' : '' ?>><?= $bedroomCount ?>+ bedrooms</option><?php endforeach; ?></select><button class="button button-dark button-small" type="submit">Apply filters</button><div class="view-toggle"><button type="button" class="view-button active" data-view="list" aria-label="List view" title="List view">☷</button><button type="button" class="view-button" data-view="split" aria-label="Split view" title="Split view">▤</button><button type="button" class="view-button" data-view="map" aria-label="Map view" title="Map view">⌖</button></div></form>
        <div class="results-line"><span><strong><?= count($filteredProperties) ?> homes</strong> that might feel like yours</span><span class="sort-button">Newest first</span></div>
        <div class="listing-layout grid-only"><div class="property-grid listing-grid"><?php foreach ($filteredProperties as $property) { property_card($property, true); } ?><?php if (!$filteredProperties): ?><p class="empty-results">No homes match those filters yet. Try a different neighborhood or budget.</p><?php endif; ?></div><div class="map-placeholder"><div id="listings-map" class="leaflet-map" data-properties="<?= h(json_encode($mapProperties, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE)) ?>"></div><p class="map-note"><?= $mapProperties ? 'Pins show listed homes with saved coordinates.' : 'No listing coordinates yet. Add latitude and longitude when editing a property.' ?></p></div></div>
    </main>
<?php elseif ($page === 'landlord-property'): ?>
    <main class="page-wrap landlord-listing-page">
        <?php if ($landlordProperty): $ownerStatusClass = $landlordProperty['status'] === 'available' ? 'status-active' : ($landlordProperty['status'] === 'rented' ? 'status-rented' : ($landlordProperty['status'] === 'reserved' ? 'status-due' : 'status-pending')); ?>
            <a class="back-link" href="<?= h(page_url('landlord')) ?>">← Back to landlord workspace</a>
            <div class="landlord-listing-heading"><div><p class="eyebrow">YOUR PROPERTY · OWNER VIEW</p><h1><?= h($landlordProperty['title']) ?></h1><p><?= h($landlordProperty['address']) ?> · <?= h($landlordProperty['location']) ?></p></div><span class="status-pill <?= h($ownerStatusClass) ?>"><?= h(ucfirst($landlordProperty['status'])) ?></span></div>
            <div class="landlord-listing-layout">
                <div class="landlord-listing-main">
                    <div class="landlord-owner-gallery photo-gallery-grid" data-photo-count="<?= count($landlordPropertyPhotos) ?>"><?php foreach ($landlordPropertyPhotos as $photoIndex => $photo): ?><div class="photo-gallery-item"><img src="<?= h($photo) ?>" alt="<?= h($landlordProperty['title']) ?> photo <?= $photoIndex + 1 ?> of <?= count($landlordPropertyPhotos) ?>" <?= $photoIndex === 0 ? 'fetchpriority="high"' : 'loading="lazy"' ?>></div><?php endforeach; ?></div>
                    <section class="landlord-listing-card"><div class="owner-card-heading"><div><p class="eyebrow">PROPERTY RECORD</p><h2>At a glance</h2></div><a class="small-action" href="<?= h(page_url('property-edit', ['id' => $landlordProperty['id']])) ?>">Edit details</a></div>
                        <dl class="landlord-property-facts"><div><dt>Monthly rent</dt><dd><?= currency_amount_markup((float) $landlordProperty['price'], $landlordProperty['currency_code'], $landlordProperty['display_currency'], $exchangeRateSnapshot) ?></dd></div><div><dt>Property type</dt><dd><?= h(ucfirst($landlordProperty['type'])) ?></dd></div><div><dt>Bedrooms</dt><dd><?= h($landlordProperty['beds']) ?></dd></div><div><dt>Bathrooms</dt><dd><?= h($landlordProperty['baths']) ?></dd></div><div><dt>Area</dt><dd><?= number_format((int) $landlordProperty['area']) ?> sq ft</dd></div><div><dt>Available from</dt><dd><?= h($landlordProperty['availability_date'] ?: 'Immediately') ?></dd></div><div><dt>Neighborhood</dt><dd><?= h($landlordProperty['neighborhood'] . ', ' . $landlordProperty['city']) ?></dd></div><div><dt>Map coordinates</dt><dd><?= $landlordProperty['latitude'] !== null && $landlordProperty['longitude'] !== null ? h($landlordProperty['latitude'] . ', ' . $landlordProperty['longitude']) : 'Not set' ?></dd></div><div><dt>Active tenancy</dt><dd><?= $landlordProperty['has_active_lease'] ? 'Occupied' : 'None' ?></dd></div></dl>
                    </section>
                    <section class="landlord-listing-card landlord-description-card"><p class="eyebrow">PROPERTY DESCRIPTION</p><h2>About this home</h2><p><?= nl2br(h($landlordProperty['description'])) ?></p></section>
                    <?php if ($landlordPropertyServices): ?><section class="landlord-listing-card landlord-services-card"><p class="eyebrow">OPTIONAL SERVICES</p><h2>Services you offer</h2><ul><?php foreach ($landlordPropertyServices as $service): ?><li><strong><?= h($service['name']) ?></strong><span><?= (float) $service['price'] > 0 ? currency_amount_markup((float) $service['price'], $landlordProperty['currency_code'], $landlordProperty['display_currency'], $exchangeRateSnapshot) : 'Free' ?></span></li><?php endforeach; ?></ul></section><?php endif; ?>
                </div>
                <aside class="landlord-listing-controls"><p class="eyebrow">PRIVATE MANAGEMENT VIEW</p><h2>Manage this property</h2><p>This owner-only page shows your saved listing details. It is separate from the tenant-facing listing.</p><a class="button button-dark full-width" href="<?= h(page_url('property-edit', ['id' => $landlordProperty['id']])) ?>">Edit property <span>↗</span></a><?php if ($landlordProperty['status'] === 'available'): ?><a class="button button-outline full-width" href="<?= h(page_url('property', ['id' => $landlordProperty['id']])) ?>" target="_blank" rel="noopener">Preview public listing ↗</a><?php endif; ?><section class="property-contract-template" id="property-contract-template"><p class="eyebrow">TENANT CONTRACT</p><h3>Property contract template</h3><p>Upload a reusable PDF. New tenancies inherit it, and current tenants without a contract will receive it in their portal.</p><?php if ($landlordPropertyContract): ?><div class="contract-template-current"><strong><?= h($landlordPropertyContract['original_name']) ?></strong><small>Saved <?= h(date('M j, Y', strtotime($landlordPropertyContract['uploaded_at']))) ?></small></div><?php else: ?><p class="contract-required-note">No reusable contract uploaded for this property yet.</p><?php endif; ?><form class="server-form" method="post" enctype="multipart/form-data" action="<?= h(page_url('landlord-property', ['id' => $landlordProperty['id']])) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="upload_property_contract_template"><input type="hidden" name="property_id" value="<?= h($landlordProperty['id']) ?>"><label><?= $landlordPropertyContract ? 'Replace template PDF' : 'Choose contract PDF' ?><input type="file" name="property_contract" accept="application/pdf,.pdf" required><small>PDF only · maximum 10 MB</small></label><button class="button button-dark full-width" type="submit"><?= $landlordPropertyContract ? 'Replace template' : 'Upload contract template' ?></button></form><a class="text-link" href="<?= h(page_url('landlord')) ?>#contracts">View active lease contracts <span>↗</span></a></section><div class="owner-control-note"><strong>Listing status</strong><span class="status-pill <?= h($ownerStatusClass) ?>"><?= h(ucfirst($landlordProperty['status'])) ?></span><small>Last updated <?= h(date('M j, Y', strtotime($landlordProperty['updated_at']))) ?></small></div></aside>
            </div>
        <?php else: ?><div class="empty-state"><h1>Property not found</h1><p>This property is unavailable or is not linked to your landlord account.</p><a class="button button-dark" href="<?= h(page_url('landlord')) ?>">Back to your workspace</a></div><?php endif; ?>
    </main>
<?php elseif (!$isAdmin && $page === 'property' && $selectedProperty): ?>
    <main class="page-wrap detail-page">
        <a class="back-link" href="<?= h(page_url('rentals')) ?>">← Back to homes</a>
        <div class="detail-title"><div><p class="eyebrow"><?= h($selectedProperty['location']) ?> · <?= h(ucfirst($selectedProperty['type'])) ?></p><h1><?= h($selectedProperty['name']) ?></h1><p><?= h($selectedProperty['address']) ?></p></div><div class="detail-price"><strong><?= currency_amount_markup((float) $selectedProperty['price'], $selectedProperty['currency_code'], $selectedProperty['display_currency'], $exchangeRateSnapshot) ?></strong><span>/ month</span></div></div>
        <?php $galleryPhotos = $selectedPhotos ?: [$selectedProperty['image']]; ?>
        <div class="property-photo-gallery photo-gallery-grid" data-photo-count="<?= count($galleryPhotos) ?>"><?php foreach ($galleryPhotos as $photoIndex => $photo): ?><div class="photo-gallery-item"><img src="<?= h($photo) ?>" alt="<?= h($selectedProperty['name']) ?> photo <?= $photoIndex + 1 ?> of <?= count($galleryPhotos) ?>" <?= $photoIndex === 0 ? 'fetchpriority="high"' : 'loading="lazy"' ?>></div><?php endforeach; ?></div>
        <div class="detail-columns"><div class="detail-content"><div class="spec-row"><span>⌂ <b><?= h($selectedProperty['beds']) ?></b> bedrooms</span><span>♧ <b><?= h($selectedProperty['baths']) ?></b> bathrooms</span><span>▧ <b><?= number_format((int) $selectedProperty['area']) ?></b> sq ft</span><span class="availability">Available</span></div><h2>A little more room for <em>life.</em></h2><p><?= nl2br(h($selectedProperty['description'])) ?></p><h3>Property details</h3><div class="amenity-grid"><span><?= h(ucfirst($selectedProperty['type'])) ?></span><span><?= h($selectedProperty['location']) ?></span><span>Available from <?= h($selectedProperty['availability_date'] ?: 'now') ?></span></div><div class="detail-location"><div id="property-detail-map" class="leaflet-map" data-properties="<?= h(json_encode($detailMapProperties, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE)) ?>"></div><div><strong><?= h($selectedProperty['location']) ?></strong><small><?= h($selectedProperty['address']) ?></small><?php if ($selectedProperty['latitude'] === null || $selectedProperty['longitude'] === null): ?><small>Map coordinates have not been added yet.</small><?php endif; ?></div><p class="map-note detail-map-note"><?= $detailMapProperties ? 'Pin shows this property.' : 'No map coordinates saved for this property.' ?></p></div></div><aside class="booking-card"><p class="eyebrow">Make it yours</p><h3>Come take a look.</h3><p>Book a viewing or ask our local team a question.</p><a class="button button-dark full-width" href="<?= h(page_url('application', ['id' => $selectedProperty['id']])) ?>">Apply online <span>↗</span></a><button class="button button-outline full-width" type="button" data-modal-open="enquiry-modal">Send an enquiry</button><button class="text-button full-width" type="button" data-modal-open="enquiry-modal">◷ &nbsp;Book a viewing</button><small>Usually replies within one business day.</small></aside></div>
        <?php if ($selectedPropertyServices): ?><section class="property-services-public"><p class="eyebrow">AVAILABLE WITH THIS HOME</p><h2>Property services</h2><ul><?php foreach ($selectedPropertyServices as $service): ?><li><strong><?= h($service['name']) ?></strong><span><?= (float) $service['price'] > 0 ? currency_amount_markup((float) $service['price'], $selectedProperty['currency_code'], $selectedProperty['display_currency'], $exchangeRateSnapshot) : 'Free' ?></span></li><?php endforeach; ?></ul></section><?php endif; ?>
    </main>
<?php elseif (!$isAdmin && $page === 'property'): ?>
    <main class="page-wrap"><div class="empty-state"><h1>Home not found</h1><p>This listing may no longer be available.</p><a class="button button-dark" href="<?= h(page_url('rentals')) ?>">Browse available homes</a></div></main>
<?php elseif (!$isAdmin && $page === 'application' && isset($_GET['submitted'])): ?>
    <main class="form-page"><div class="submission-success"><span>✓</span><p class="eyebrow">APPLICATION RECEIVED</p><h1>Thanks for <em>applying.</em></h1><p>Your application and documents have been securely saved. The property team will follow up with you.</p><a class="button button-dark" href="<?= h(page_url('rentals')) ?>">Back to rentals</a></div></main>
<?php elseif (!$isAdmin && $page === 'application'): ?>
    <main class="form-page">
        <a class="back-link" href="<?= h(page_url('property', ['id' => $selectedProperty['id'] ?? 0])) ?>">← Back to property</a>
        <div class="form-heading"><p class="eyebrow"><?= h($selectedProperty['name'] ?? 'Rental application') ?> · $<?= number_format((float) ($selectedProperty['price'] ?? 0)) ?> / month</p><h1>Your next chapter <em>starts here.</em></h1><p>Tell us a little about yourself. It takes about 10 minutes.</p></div>
        <?php if (!$selectedProperty): ?>
            <div class="empty-state"><p>Please choose an available home before applying.</p><a class="button button-dark" href="<?= h(page_url('rentals')) ?>">Browse rentals</a></div>
        <?php else: ?>
            <div class="stepper"><div class="step active"><span>1</span><small>Personal info</small></div><i></i><div class="step"><span>2</span><small>Work &amp; income</small></div><i></i><div class="step"><span>3</span><small>Rental history</small></div><i></i><div class="step"><span>4</span><small>Review</small></div></div>
            <form class="application-form server-form" data-multi-step method="post" enctype="multipart/form-data" action="<?= h(page_url('application', ['id' => $selectedProperty['id']])) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="submit_application">
                <input type="hidden" name="property_id" value="<?= h($selectedProperty['id']) ?>">
                <div class="form-step active">
                    <h2>First, the basics.</h2><p>How can we get to know you?</p>
                    <div class="input-grid">
                        <label>First name<input name="first_name" required autocomplete="given-name" placeholder="e.g. Alex"></label>
                        <label>Last name<input name="last_name" required autocomplete="family-name" placeholder="e.g. Kamau"></label>
                        <label>Email address<input name="email" required type="email" autocomplete="email" placeholder="alex@email.com"></label>
                        <label>Phone number<input name="phone" required type="tel" autocomplete="tel" placeholder="+254 700 000 000"></label>
                    </div>
                    <label class="check-line"><input type="checkbox" required> I agree to the privacy notice and application terms.</label>
                    <div class="form-actions"><span>Step 1 of 4</span><button class="button button-dark next-step" type="button">Continue <span>→</span></button></div>
                </div>
                <div class="form-step">
                    <h2>Tell us about your work and income.</h2><p>Share your employment status and where your income comes from.</p>
                    <div class="input-grid">
                        <label>Employment status
                            <select name="employment_status" required data-employment-status-select>
                                <option value="">Choose one</option><option value="Employed">Employed</option><option value="Self-employed">Self-employed</option><option value="Other income">Other income</option>
                                <?php foreach ($employmentStatusOptions as $employmentStatusOption): ?><option value="<?= h($employmentStatusOption) ?>"><?= h($employmentStatusOption) ?></option><?php endforeach; ?>
                                <option value="other">Other</option>
                            </select>
                        </label>
                        <label data-employment-status-other hidden>Add employment status<input name="employment_status_details" maxlength="60"><small>This option will be saved for future applications.</small></label>
                        <label>Source of income
                            <select name="income_source" required data-income-source-select>
                                <option value="">Choose one</option>
                                <option value="Salary / wages">Salary / wages</option><option value="Self-employment">Self-employment</option><option value="Business income">Business income</option><option value="Rental income">Rental income</option><option value="Pension / retirement">Pension / retirement</option><option value="Investments">Investments</option><option value="Family support">Family support</option><option value="Government assistance">Government assistance</option>
                                <?php foreach ($incomeSourceOptions as $incomeSourceOption): ?><option value="<?= h($incomeSourceOption) ?>"><?= h($incomeSourceOption) ?></option><?php endforeach; ?>
                                <option value="other">Other</option>
                            </select>
                        </label>
                        <label data-income-source-other hidden>Specify source of income<input name="income_source_details" maxlength="80"><small>This option will be saved for future applications.</small></label>
                        <label>Employer / business<input name="employer" required placeholder="Company name"></label>
                        <label>Monthly income<input name="monthly_income" required type="number" min="0" step="0.01" placeholder="0"></label>
                        <label>Proof of income<div class="upload-box">＋ <span>Choose a file or drop it here<small>PDF, JPG or PNG · max 10 MB</small></span><input name="income_document" type="file" accept=".pdf,image/jpeg,image/png,image/webp"></div></label>
                    </div>
                    <div class="form-actions"><button class="button button-outline prev-step" type="button">← Back</button><span>Step 2 of 4</span><button class="button button-dark next-step" type="button">Continue <span>→</span></button></div>
                </div>
                <div class="form-step">
                    <h2>Where have you called home?</h2><p>Share a little about your rental history.</p>
                    <div class="input-grid">
                        <label>Current address<input name="current_address" required placeholder="Street address"></label>
                        <label>How long have you lived there?<input name="rental_duration" required placeholder="e.g. 2 years"></label>
                        <label>Previous landlord name<input name="previous_landlord" placeholder="Optional"></label>
                        <label>Previous landlord contact<input name="previous_landlord_contact" placeholder="Phone or email"></label>
                    </div>
                    <div class="form-actions"><button class="button button-outline prev-step" type="button">← Back</button><span>Step 3 of 4</span><button class="button button-dark next-step" type="button">Review <span>→</span></button></div>
                </div>
                <div class="form-step">
                    <h2>Ready to send?</h2><p>Review your details, then submit your application.</p>
                    <label>Identification document<div class="upload-box">＋ <span>Upload your ID<small>PDF, JPG or PNG · max 10 MB</small></span><input name="id_document" type="file" accept=".pdf,image/jpeg,image/png,image/webp" required></div></label>
                    <p class="privacy-note">Your documents are stored privately and are only available to authorized staff.</p>
                    <div class="form-actions"><button class="button button-outline prev-step" type="button">← Back</button><span>Step 4 of 4</span><button class="button button-dark" type="submit">Submit application <span>↗</span></button></div>
                </div>
            </form>
        <?php endif; ?>
    </main>
<?php elseif (!$isAdmin && $page === 'landlords'): ?>
    <main><section class="service-hero"><div><p class="eyebrow">For property owners</p><h1>Your property.<br><em>In good hands.</em></h1><p>Thoughtful property management that protects your investment and makes renting feel easier for everyone.</p><div class="landlord-account-actions"><?php if ($currentUser && $currentUser['role'] === 'landlord'): ?><a class="button button-dark" href="<?= h(page_url('landlord')) ?>">Open landlord portal <span>↗</span></a><?php else: ?><a class="button button-dark" href="<?= h(page_url('register', ['role' => 'landlord'])) ?>">Register <span>↗</span></a><a class="button button-outline" href="<?= h(page_url('login', ['role' => 'landlord'])) ?>">Landlord login</a><?php endif; ?><a class="text-link" href="#landlord-form">Talk to our team <span>↘</span></a></div></div><div class="service-hero-image"></div></section><section class="section services-section"><div class="section-heading"><div><p class="eyebrow">Less admin, more peace of mind</p><h2>We take care of <em>the details.</em></h2></div><p>From finding the right tenant to keeping your home in good shape, we’re here for the whole journey.</p></div><div class="service-cards"><article><span>01</span><h3>Tenant placement</h3><p>Careful screening, clear communication, and a good fit for your property.</p></article><article><span>02</span><h3>Full management</h3><p>Rent collection, maintenance coordination, and friendly tenant support.</p></article><article><span>03</span><h3>Local expertise</h3><p>Practical guidance on pricing, presentation, and the rental market.</p></article></div><div class="fee-banner"><div><p class="eyebrow">Straightforward from day one</p><h3>Clear fees. No surprises.</h3></div><p>Management plans are tailored to each home. We’ll walk you through the options and costs before you decide.</p><a class="text-link" href="#landlord-form">Ask about plans <span>↗</span></a></div></section><section class="landlord-form-section" id="landlord-form"><div><p class="eyebrow">Start a conversation</p><h2>Tell us about <em>your property.</em></h2><p>We’ll get back to you within one business day.</p></div><form class="contact-form server-form" method="post" action="<?= h(page_url('landlords')) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="landlord_lead"><label>Property address<input name="property_address" required placeholder="Street, neighborhood, city"></label><div class="input-grid"><label>Property type<select name="property_type" data-landlord-property-type-select><option value="house">House</option><option value="apartment">Apartment</option><option value="townhouse">Townhouse</option><option value="studio">Studio</option><?php foreach ($propertyTypeOptions as $customType): ?><option value="<?= h($customType) ?>"><?= h($customType) ?></option><?php endforeach; ?><option value="other">Other</option></select></label><label data-landlord-property-type-other hidden>Specify property type<input name="property_type_details" maxlength="80"><small>This option will be saved for future listings.</small></label><label>Bedrooms<select name="bedrooms"><option value="1">1 bedroom</option><option value="2">2 bedrooms</option><option value="3">3 bedrooms</option><option value="4">4+ bedrooms</option></select></label></div><div class="input-grid"><label>Your name<input name="name" required placeholder="Full name"></label><label>Email address<input name="email" required type="email" placeholder="you@email.com"></label></div><label>Phone<input name="phone" type="tel" placeholder="Optional"></label><button class="button button-dark" type="submit">Request a consultation <span>↗</span></button></form></section></main>
<?php elseif (!$isAdmin && $page === 'support'): ?>
    <main class="page-wrap"><div class="page-intro"><p class="eyebrow">We’re here for you</p><h1>Home should feel <em>taken care of.</em></h1><p>From everyday questions to urgent repairs, our team is just a message away.</p></div>
        <div class="support-actions"><a href="#maintenance"><span class="support-icon">⌁</span><strong>Submit a maintenance request</strong><small>For tenants with an active lease</small><b>↗</b></a><div class="emergency-card"><span class="support-icon">!</span><strong>Need urgent help?</strong><small>For emergencies, call +254 700 555 010<br>Available 24 hours, every day.</small></div><a href="<?= h(page_url($currentUser && $currentUser['role'] === 'tenant' ? 'tenant-payments' : 'login')) ?>"><span class="support-icon">↗</span><strong>Tenant portal</strong><small>Payments, contracts, and updates</small><b>↗</b></a></div>
        <section class="support-lower" id="maintenance"><div><p class="eyebrow">Let’s get it sorted</p><h2>Maintenance <em>request.</em></h2><p><?= $tenantMaintenanceLeases ? 'Choose an active rental to send your request directly to its landlord.' : ($currentUser && $currentUser['role'] === 'tenant' ? 'Maintenance requests require an active rental linked to your tenant account. Contact your landlord if your rental is missing.' : 'Sign in with a tenant account linked to an active rental to send a request directly to its landlord.') ?></p>
            <?php if ($tenantMaintenanceLeases): ?><form class="contact-form server-form" method="post" enctype="multipart/form-data" action="<?= h(page_url('support')) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="maintenance_request">
                <label>Rental property<select name="lease_id" required><option value="">Choose your rental</option><?php foreach ($tenantMaintenanceLeases as $lease): ?><option value="<?= h($lease['id']) ?>"><?= h($lease['title']) ?> · <?= h($lease['address']) ?></option><?php endforeach; ?></select></label>
                <div class="input-grid"><label>Issue type<select name="category"><option>Plumbing</option><option>Electrical</option><option>Heating / cooling</option><option>Appliance</option><option>Other</option></select></label><label>Urgency<select name="urgency"><option value="routine">Routine</option><option value="urgent">Urgent</option><option value="emergency">Emergency</option></select></label></div>
                <label>What’s going on?<textarea name="description" rows="4" required placeholder="A few details help your landlord respond"></textarea></label><label>Photo (optional)<div class="upload-box">＋ <span>Add a photo<small>JPG, PNG, or WebP · max 10 MB</small></span><input name="photo" type="file" accept="image/jpeg,image/png,image/webp"></div></label><button class="button button-dark" type="submit">Send to landlord <span>↗</span></button>
            </form><?php elseif (!$currentUser): ?><a class="button button-dark" href="<?= h(page_url('login', ['role' => 'tenant'])) ?>">Tenant sign in <span>↗</span></a><?php elseif ($currentUser['role'] !== 'tenant'): ?><p class="maintenance-access-note">Maintenance requests are available to tenants with active rentals.</p><?php endif; ?></div>
            <div class="faq-list"><p class="eyebrow">A few helpful answers</p><h2>Common <em>questions.</em></h2><details><summary>How do I pay my rent? <span>＋</span></summary><p>Use your tenant portal for payment details and receipts. If you need help accessing it, contact our team.</p></details><details><summary>When will a repair be handled? <span>＋</span></summary><p>We acknowledge requests within one business day. Emergency issues should be phoned through immediately.</p></details><details><summary>Can I add someone to my lease? <span>＋</span></summary><p>Yes. Contact your property manager so we can guide you through the required paperwork.</p></details></div>
        </section></main>
<?php elseif (!$isAdmin && $page === 'about'): ?>
    <main><section class="about-hero"><p class="eyebrow">A little about us</p><h1>Good homes make<br><em>good things possible.</em></h1><p>We’re a local team with a simple belief: renting works better when people come first.</p></section><section class="about-story"><div class="about-image"></div><div><p class="eyebrow">People before paperwork</p><h2>We make the moving parts <em>feel simple.</em></h2><p>Haven & Key began with a practical idea: finding and caring for a home should feel clear, considered, and human. Today, we bring that same care to every renter, owner, and neighborhood we work with.</p><p>Our team pairs local knowledge with hands-on service, so there’s always a real person ready to help you take the next step.</p><a class="text-link" href="<?= h(page_url('rentals')) ?>">Explore our homes <span>↗</span></a></div></section><section class="contact-band"><div><p class="eyebrow">Come say hello</p><h2>We’re right around <em>the corner.</em></h2><p>Westlands, Nairobi · Monday–Friday, 9am–5pm</p><p><a href="mailto:hello@havenandkey.example">hello@havenandkey.example</a> · +254 700 555 010</p><div class="contact-location-map"><iframe title="Map of Westlands, Nairobi" src="https://www.openstreetmap.org/export/embed.html?bbox=36.79%2C-1.28%2C36.83%2C-1.25&amp;layer=mapnik&amp;marker=-1.265%2C36.81" loading="lazy"></iframe><small>Map area: Westlands, Nairobi</small></div></div><form class="contact-form server-form" method="post" action="<?= h(page_url('about')) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="contact_message"><label>Your name<input name="name" required placeholder="Full name"></label><label>Email address<input name="email" required type="email" placeholder="you@email.com"></label><label>How can we help?<textarea name="message" rows="3" placeholder="Write us a note"></textarea></label><button class="button button-dark" type="submit">Send a message <span>↗</span></button></form></section></main>
<?php elseif ($page === 'landlord'): ?>
    <main class="page-wrap"><div class="page-intro"><p class="eyebrow">LANDLORD WORKSPACE</p><h1>Your properties, <em>at a glance.</em></h1><p>Welcome, <?= h($currentUser['name']) ?>. Your account is active.</p></div><nav class="landlord-quick-nav" aria-label="Landlord workspace"><a href="#applications">Applications</a><a href="#contracts">Lease contracts</a><a href="#landlord-maintenance">Maintenance</a><a href="#add-property">Add property</a></nav>
        <div class="landlord-portal-grid"><section class="landlord-portal-panel" id="properties"><div class="panel-heading"><div><h2>Your properties</h2><p>View, update, and manage your rental listings.</p></div><a class="button button-dark button-small" href="#add-property">＋ Add property</a></div>
            <?php foreach ($landlordProperties as $property): $propertyStatusClass = $property['status'] === 'available' ? 'status-active' : ($property['status'] === 'rented' ? 'status-rented' : ($property['status'] === 'reserved' ? 'status-due' : 'status-pending')); ?>
                <article class="landlord-property-row" id="property-<?= h($property['id']) ?>"><div class="landlord-property-photo-grid photo-gallery-grid" data-photo-count="<?= count($property['photos']) ?>"><?php foreach ($property['photos'] as $photoIndex => $photo): ?><span class="photo-gallery-item"><img src="<?= h($photo) ?>" alt="<?= h($property['title']) ?> photo <?= $photoIndex + 1 ?> of <?= count($property['photos']) ?>" loading="lazy"></span><?php endforeach; ?></div><div class="landlord-property-info"><div class="landlord-property-title"><span><strong><?= h($property['title']) ?></strong><small><?= h($property['address']) ?> · <?= currency_amount_markup((float) $property['monthly_rent'], $property['currency_code'], $property['display_currency'], $exchangeRateSnapshot) ?>/month</small></span><span class="status-pill <?= h($propertyStatusClass) ?>"><?= h(ucfirst($property['status'])) ?></span></div>
                    <details class="landlord-property-details"><summary>View saved property details</summary><p><?= nl2br(h($property['description'])) ?></p><small><?= h(ucfirst($property['property_type'])) ?> · <?= h($property['bedrooms']) ?> bedrooms · <?= h($property['bathrooms']) ?> bathrooms · <?= h($property['area_sqft']) ?> sq ft</small><small><?= h($property['neighborhood']) ?>, <?= h($property['city']) ?> · Available from <?= h($property['availability_date'] ?: 'now') ?></small><small><?= $property['latitude'] !== null && $property['longitude'] !== null ? 'Map coordinates: ' . h($property['latitude']) . ', ' . h($property['longitude']) : 'No map coordinates saved.' ?></small><small>Services: <?= h($property['service_summary'] ?: 'None added') ?></small></details>
                    <details class="landlord-inline-contract" <?= $property['contract_template_name'] ? '' : 'open' ?>><summary><?= $property['contract_template_name'] ? 'Replace property lease contract template' : 'Upload lease contract template' ?></summary><p>Upload a PDF now, even before a tenant is assigned. New tenancies use this contract automatically, and existing tenants without a contract receive it when uploaded.</p><?php if ($property['contract_template_name']): ?><small>Current template: <?= h($property['contract_template_name']) ?></small><?php endif; ?><form class="server-form" method="post" enctype="multipart/form-data" action="<?= h(page_url('landlord-property', ['id' => $property['id']])) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="upload_property_contract_template"><input type="hidden" name="property_id" value="<?= h($property['id']) ?>"><label>Lease contract PDF<input type="file" name="property_contract" accept="application/pdf,.pdf" required><small>PDF only · maximum 10 MB</small></label><button class="small-action" type="submit"><?= $property['contract_template_name'] ? 'Replace template' : 'Upload lease contract' ?></button></form></details>
                    <details class="landlord-inline-contract landlord-inline-photos"><summary>Add property photos · <?= h($property['photo_count']) ?> saved</summary><p>Choose up to 5 JPG, PNG, or WebP photos at a time. Existing photos are kept; the first photo becomes the cover if none is set.</p><form class="server-form" method="post" enctype="multipart/form-data" action="<?= h(page_url('landlord', ['tab' => 'listings'])) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="upload_property_photos"><input type="hidden" name="property_id" value="<?= h($property['id']) ?>"><label>Photo files<input type="file" name="property_photos[]" accept="image/jpeg,image/png,image/webp" multiple required><small>Up to 5 images · maximum 10 MB each</small></label><button class="small-action" type="submit">Add photos</button></form></details>
                    <div class="landlord-property-actions"><a class="small-action" href="<?= h(page_url('property-edit', ['id' => $property['id']])) ?>">Edit</a><a class="small-action" href="<?= h(page_url('landlord-property', ['id' => $property['id']])) ?>">Manage listing &amp; contract</a><form method="post" action="<?= h(page_url('landlord')) ?>" onsubmit="return confirm('Remove this property? Properties with rental or application history will be hidden to preserve those records.')"><?= csrf_field() ?><input type="hidden" name="action" value="delete_property"><input type="hidden" name="id" value="<?= h($property['id']) ?>"><button class="row-menu" type="submit">Delete</button></form></div>
                </div></article>
            <?php endforeach; ?><?php if (!$landlordProperties): ?><p class="empty-state-small">No properties yet. Add your first listing below.</p><?php endif; ?>
        </section><section class="landlord-portal-panel"><h2>Billing</h2><?php foreach ($landlordInvoices as $invoice): ?><div class="landlord-invoice-row"><span><strong><?= h($invoice['reference']) ?> · $<?= number_format((float) $invoice['amount'], 2) ?></strong><small>Due <?= h(date('M j, Y', strtotime($invoice['due_date']))) ?></small></span><span class="status-pill <?= $invoice['status'] === 'paid' ? 'status-paid' : 'status-due' ?>"><?= h(ucfirst($invoice['status'])) ?></span></div><?php endforeach; ?><?php if (!$landlordInvoices): ?><p class="empty-state-small">No invoices are linked to your account.</p><?php endif; ?></section></div>
        <section class="landlord-workspace-section" id="applications"><div class="workspace-section-heading"><div><p class="eyebrow">TENANT CANDIDATES</p><h2>Applications for your properties</h2><p>Review applications submitted for listings you own. Applicant documents remain available to authorized staff only.</p></div></div>
            <div class="landlord-application-list">
                <?php foreach ($landlordApplications as $application): $applicationStatusClass = $application['status'] === 'approved' ? 'status-active' : ($application['status'] === 'declined' ? 'status-overdue' : ($application['status'] === 'in_review' ? 'status-due' : 'status-pending')); ?>
                    <article class="landlord-application-card">
                        <div class="landlord-application-heading"><div><h3><?= h($application['first_name'] . ' ' . $application['last_name']) ?></h3><small><?= h($application['property_title']) ?> · Applied <?= h(date('M j, Y', strtotime($application['submitted_at']))) ?></small></div><span class="status-pill <?= h($applicationStatusClass) ?>"><?= h(ucwords(str_replace('_', ' ', $application['status']))) ?></span></div>
                        <div class="landlord-application-details"><span><?= h($application['email']) ?> · <?= h($application['phone']) ?></span><span>Employment: <?= h($application['employment_status'] ?: 'Not provided') ?> · Source of income: <?= h($application['income_source'] ?: 'Not provided') ?><?php if ($application['monthly_income'] !== null): ?> · $<?= number_format((float) $application['monthly_income'], 2) ?>/month<?php endif; ?></span></div>
                        <?php if (in_array($application['status'], ['pending', 'in_review'], true)): ?><form method="post" action="<?= h(page_url('landlord', ['tab' => 'applications'])) ?>" class="inline-form landlord-application-review"><?= csrf_field() ?><input type="hidden" name="action" value="review_application"><input type="hidden" name="id" value="<?= h($application['id']) ?>"><label>Update status<select name="status"><option value="in_review">In review</option><option value="approved">Approve</option><option value="declined">Decline</option></select></label><button class="small-action" type="submit">Save decision</button></form><?php endif; ?>
                    </article>
                <?php endforeach; ?>
                <?php if (!$landlordApplications): ?><p class="empty-state-small">No applications have been submitted for your properties yet.</p><?php endif; ?>
            </div>
        </section>
        <section class="landlord-workspace-section" id="contracts"><div class="workspace-section-heading"><div><p class="eyebrow">TENANCY DOCUMENTS</p><h2>Lease contracts</h2><p>Upload a PDF for each active tenancy here. To prepare one before a tenancy exists, use the open “Upload lease contract template” section on that property card above.</p></div></div>
            <?php foreach ($landlordLeases as $lease): ?><article class="landlord-contract-row"><div><strong><?= h($lease['property_title']) ?> · <?= h($lease['tenant_name']) ?></strong><small><?= h($lease['tenant_email']) ?> · Rent <?= currency_amount_markup((float) $lease['monthly_rent'], $lease['rent_currency'], $lease['display_currency'], $exchangeRateSnapshot) ?>/month</small><?php if ($lease['contract_id']): ?><small>Current file: <?= h($lease['contract_name']) ?></small><?php else: ?><small class="contract-required-note">No contract uploaded; tenant rent submissions remain locked.</small><?php endif; ?></div><div class="landlord-contract-actions"><?php if ($lease['contract_id']): ?><a class="small-action" href="<?= h(page_url('contract', ['id' => $lease['contract_id']])) ?>" target="_blank" rel="noopener">Open / print</a><a class="small-action" href="<?= h(page_url('contract', ['id' => $lease['contract_id'], 'download' => 1])) ?>">Download</a><?php endif; ?><form class="server-form" method="post" enctype="multipart/form-data" action="<?= h(page_url('landlord', ['tab' => 'contracts'])) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="upload_lease_contract"><input type="hidden" name="lease_id" value="<?= h($lease['id']) ?>"><label><?= $lease['contract_id'] ? 'Replace contract PDF' : 'Upload contract PDF' ?><input type="file" name="lease_contract" accept="application/pdf,.pdf" required></label><button class="small-action" type="submit"><?= $lease['contract_id'] ? 'Replace' : 'Upload' ?></button></form></div></article><?php endforeach; ?>
            <?php if (!$landlordLeases): ?><p class="empty-state-small">No active tenancies yet. <a href="#properties">Upload a lease contract template on a property card</a>; its contract will be assigned when a tenancy is created.</p><?php endif; ?>
        </section>
        <section class="landlord-workspace-section" id="landlord-maintenance"><div class="workspace-section-heading"><div><p class="eyebrow">PROPERTY CARE</p><h2>Maintenance requests</h2><p>Requests from tenants on your active leases are routed here for you to manage.</p></div></div>
            <div class="landlord-ticket-grid"><?php foreach ($landlordMaintenanceRows as $ticket): $ticketStatusClass = $ticket['status'] === 'resolved' ? 'status-active' : ($ticket['status'] === 'in_progress' ? 'status-due' : 'status-pending'); ?><article class="ticket-card"><div><span class="status-pill <?= in_array($ticket['urgency'], ['urgent', 'emergency'], true) ? 'status-overdue' : 'status-due' ?>"><?= h(ucfirst($ticket['urgency'])) ?></span><span class="ticket-time"><?= h(date('M j, Y', strtotime($ticket['created_at']))) ?></span></div><h3><?= h($ticket['category']) ?></h3><p><?= h($ticket['property_address']) ?></p><p><?= nl2br(h($ticket['description'])) ?></p><div class="ticket-tenant"><span class="avatar"><?= h(strtoupper(substr($ticket['submitted_name'], 0, 2))) ?></span><span><strong><?= h($ticket['submitted_name']) ?></strong><small><?= h($ticket['submitted_email'] ?: 'No email provided') ?></small></span></div><div class="ticket-footer"><span class="status-pill <?= h($ticketStatusClass) ?>"><?= h(ucwords(str_replace('_', ' ', $ticket['status']))) ?></span><form method="post" action="<?= h(page_url('landlord', ['tab' => 'maintenance'])) ?>" class="inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="update_maintenance"><input type="hidden" name="id" value="<?= h($ticket['id']) ?>"><select name="status" aria-label="Update maintenance status"><option value="open" <?= $ticket['status'] === 'open' ? 'selected' : '' ?>>Open</option><option value="in_progress" <?= $ticket['status'] === 'in_progress' ? 'selected' : '' ?>>In progress</option><option value="resolved" <?= $ticket['status'] === 'resolved' ? 'selected' : '' ?>>Resolved</option></select><button class="small-action" type="submit">Save</button></form></div></article><?php endforeach; ?><?php if (!$landlordMaintenanceRows): ?><p class="empty-state-small">No maintenance requests are currently assigned to you.</p><?php endif; ?></div>
        </section>
        <details class="landlord-add-property" id="add-property"><summary><span><p class="eyebrow">NEW LISTING</p><strong>Add a property</strong><small>Open the editor only when you’re ready to create a listing.</small></span><span class="landlord-add-property-toggle">＋ Add property <b aria-hidden="true">⌄</b></span></summary><div class="landlord-add-property-content"><p>Your listing will appear publicly when its status is set to Available.</p><?php render_property_editor_form(null, [], true); ?></div></details>
    </main>
<?php elseif ($page === 'tenant-payments'): ?>
    <?php $confirmedByLease = []; $pendingByLease = []; foreach ($tenantPaymentBalances as $paymentBalance) { if ($paymentBalance['status'] === 'confirmed') { $confirmedByLease[(int) $paymentBalance['lease_id']] = (float) $paymentBalance['submitted_amount']; } elseif ($paymentBalance['status'] === 'pending') { $pendingByLease[(int) $paymentBalance['lease_id']] = (float) $paymentBalance['submitted_amount']; } } ?>
    <main class="page-wrap tenant-payments-page"><div class="page-intro"><p class="eyebrow">TENANT PORTAL</p><h1>Rent payments, <em>made clear.</em></h1><p>Review your current rent balance and submit a M-Pesa or bank transfer reference for staff verification.</p></div>
        <?php if (!$tenantLeases): ?><div class="empty-state tenant-no-lease"><h2>No active tenancy linked yet</h2><p>Your rent balances will appear here once the property team assigns an active lease to your account.</p><a class="button button-outline" href="<?= h(page_url('support')) ?>">Contact tenant support</a></div><?php else: ?>
            <section class="tenant-rent-grid"><?php foreach ($tenantLeases as $lease): $leaseId = (int) $lease['id']; $rentDue = (float) $lease['monthly_rent']; $confirmedAmount = $confirmedByLease[$leaseId] ?? 0; $pendingAmount = $pendingByLease[$leaseId] ?? 0; $submitBalance = max(0, $rentDue - $confirmedAmount - $pendingAmount); ?>
                <article class="tenant-rent-card"><div class="tenant-rent-heading"><div><p class="eyebrow"><?= h($lease['property_address']) ?></p><h2><?= h($lease['property_title']) ?></h2></div><span class="status-pill <?= $submitBalance <= 0 ? 'status-paid' : 'status-due' ?>"><?= $submitBalance <= 0 ? 'Up to date / pending' : 'Rent due' ?></span></div>
                    <?php if ($lease['contract_id']): ?><div class="tenant-contract-links"><strong>Tenancy contract · <?= h($lease['contract_name']) ?></strong><a class="small-action" href="<?= h(page_url('contract', ['id' => $lease['contract_id']])) ?>" target="_blank" rel="noopener">Open / print PDF</a><a class="small-action" href="<?= h(page_url('contract', ['id' => $lease['contract_id'], 'download' => 1])) ?>">Download PDF</a></div><?php else: ?><p class="contract-required-note">Rent submissions are locked until your landlord uploads your tenancy contract.</p><?php endif; ?>
                    <div class="tenant-rent-stats"><div><small>Monthly rent</small><strong><?= currency_amount_markup($rentDue, $lease['rent_currency'], $lease['display_currency'], $exchangeRateSnapshot) ?></strong></div><div><small>Confirmed this month</small><strong><?= currency_amount_markup($confirmedAmount, $lease['rent_currency'], $lease['display_currency'], $exchangeRateSnapshot) ?></strong></div><div><small>Awaiting review</small><strong><?= currency_amount_markup($pendingAmount, $lease['rent_currency'], $lease['display_currency'], $exchangeRateSnapshot) ?></strong></div><div><small>Available to submit</small><strong><?= currency_amount_markup($submitBalance, $lease['rent_currency'], $lease['display_currency'], $exchangeRateSnapshot) ?></strong></div></div>
                    <?php if ($submitBalance > 0 && $lease['contract_id']): ?><form class="tenant-payment-form server-form" method="post" action="<?= h(page_url('tenant-payments')) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="submit_rent_payment"><input type="hidden" name="lease_id" value="<?= h($leaseId) ?>"><label>Amount paid (<?= h($lease['rent_currency']) ?>)<input name="amount" type="number" min="0.01" max="<?= h(number_format($submitBalance, 2, '.', '')) ?>" step="0.01" required></label><label>Payment method<select name="payment_method" required><option value="">Choose method</option><option value="mpesa">M-Pesa</option><option value="bank_transfer">Bank transfer</option></select></label><label>Transaction reference<input name="payment_reference" maxlength="100" required autocomplete="off" placeholder="Enter the reference from your receipt"></label><p class="payment-review-note">Use the payment details provided by your property manager. Your balance changes only after staff verifies your reference.</p><button class="button button-dark" type="submit">Submit for review</button></form><?php elseif ($submitBalance > 0): ?><p class="payment-review-note">Payment submissions become available after your landlord uploads the contract.</p><?php else: ?><p class="payment-review-note"><?= $pendingAmount > 0 ? 'A payment is awaiting verification. You cannot submit more than the remaining balance.' : 'No rent balance remains for this month.' ?></p><?php endif; ?>
                </article><?php endforeach; ?></section>
        <?php endif; ?>
        <section class="table-panel tenant-payment-history"><div class="table-toolbar"><div><h2>Payment history</h2><p>Recent payment references and staff decisions.</p></div></div><div class="table-scroll"><table><thead><tr><th>Property</th><th>Payment period</th><th>Amount</th><th>Method / reference</th><th>Status</th><th>Submitted</th></tr></thead><tbody><?php foreach ($tenantPaymentHistory as $payment): $paymentStatusClass = $payment['status'] === 'confirmed' ? 'status-paid' : ($payment['status'] === 'rejected' ? 'status-overdue' : 'status-pending'); ?><tr><td><?= h($payment['property_title']) ?></td><td><?= h(date('F Y', strtotime($payment['payment_period']))) ?></td><td><?= currency_amount_markup((float) $payment['amount'], $payment['currency_code'], $payment['display_currency'], $exchangeRateSnapshot) ?></td><td><?= h($payment['payment_method'] === 'mpesa' ? 'M-Pesa' : 'Bank transfer') ?><small><?= h($payment['payment_reference']) ?></small></td><td><span class="status-pill <?= h($paymentStatusClass) ?>"><?= h(ucfirst($payment['status'])) ?></span><?php if ($payment['review_note'] !== ''): ?><small class="payment-review-reason"><?= h($payment['review_note']) ?></small><?php endif; ?></td><td><?= h(date('M j, Y', strtotime($payment['submitted_at']))) ?></td></tr><?php endforeach; ?><?php if (!$tenantPaymentHistory): ?><tr><td colspan="6">No payment submissions yet.</td></tr><?php endif; ?></tbody></table></div></section>
    </main>
<?php elseif ($page === 'admin'): ?>
    <section class="admin-content">
        <div class="admin-heading"><div><p class="eyebrow"><?= h(date('l, F j, Y')) ?></p><h1>Good morning, <?= h(explode(' ', $currentUser['name'])[0]) ?> <span>✳</span></h1><p>Here’s the latest activity across your properties.</p></div></div>
        <div class="kpi-grid">
            <article class="kpi-card"><div><span>Active listings</span><b class="kpi-icon">⌂</b></div><strong><?= number_format($adminStats['listings']) ?></strong><small>Currently available</small><div class="sparkline green"></div></article>
            <article class="kpi-card"><div><span>Pending applications</span><b class="kpi-icon">▤</b></div><strong><?= number_format($adminStats['applications']) ?></strong><small>Awaiting review</small><div class="sparkline blue"></div></article>
            <?php if ($currentUser['role'] === 'super_admin'): ?><article class="kpi-card"><div><span>Overdue payments</span><b class="kpi-icon">＄</b></div><strong>$<?= number_format($adminStats['overdue'], 2) ?></strong><small>Outstanding invoices</small><div class="sparkline red"></div></article><?php endif; ?>
        </div>
        <div class="admin-dashboard-grid">
            <section class="admin-panel"><div class="panel-heading"><div><h2>Recent applications</h2><p>Latest applicant submissions.</p></div><a class="plain-button" href="<?= h(page_url('operations', ['tab' => 'applications'])) ?>">View applications ↗</a></div>
                <div class="activity-list"><?php foreach ($recentApplications as $activity): ?><div><span class="activity-icon green-bg">♙</span><p><strong><?= h($activity['first_name'] . ' ' . $activity['last_name']) ?></strong><small><?= h($activity['property_title']) ?></small></p><time><?= h(date('M j', strtotime($activity['submitted_at']))) ?></time></div><?php endforeach; ?><?php if (!$recentApplications): ?><p class="empty-state-small">New applications will appear here.</p><?php endif; ?></div>
            </section>
            <?php if ($currentUser['role'] === 'super_admin'): ?><section class="admin-panel"><div class="panel-heading"><div><h2>Recent sign-ups</h2><p>New accounts and landlords awaiting approval.</p></div><a class="plain-button" href="<?= h(page_url('users')) ?>">Manage users ↗</a></div><div class="activity-list"><?php foreach ($recentUsers as $activity): ?><div><span class="activity-icon green-bg">♙</span><p><strong><?= h($activity['name']) ?></strong><small><?= h(ucwords(str_replace('_', ' ', $activity['role']))) ?> · <?= h(ucfirst($activity['status'])) ?></small></p><time><?= h(date('M j', strtotime($activity['joined_at']))) ?></time></div><?php endforeach; ?><?php if (!$recentUsers): ?><p class="empty-state-small">New account sign-ups will appear here.</p><?php endif; ?></div></section><section class="admin-panel"><div class="panel-heading"><div><h2>Invoices due soon</h2><p>Landlord payments due within seven days.</p></div><a class="plain-button" href="<?= h(page_url('billing')) ?>">View billing ↗</a></div><div class="activity-list"><?php foreach ($upcomingInvoices as $invoice): ?><div><span class="activity-icon green-bg">＄</span><p><strong><?= h($invoice['landlord_name']) ?></strong><small><?= h($invoice['reference']) ?> · $<?= number_format((float) $invoice['amount'], 2) ?></small></p><time><?= h(date('M j', strtotime($invoice['due_date']))) ?></time></div><?php endforeach; ?><?php if (!$upcomingInvoices): ?><p class="empty-state-small">No invoices are due in the next seven days.</p><?php endif; ?></div></section><?php endif; ?>
            <section class="admin-panel alerts-panel"><div class="panel-heading"><div><h2>Needs your attention</h2><p>Items requiring a follow-up.</p></div><span class="alert-counter"><?= count($overdueInvoices) + $adminStats['tenant_payments'] ?></span></div>
                <?php foreach ($overdueInvoices as $invoice): ?><a href="<?= h(page_url('billing')) ?>" class="alert-item"><span class="alert-dot amber"></span><span><strong>Invoice <?= h($invoice['reference']) ?> overdue</strong><small><?= h($invoice['landlord_name']) ?> · $<?= number_format((float) $invoice['amount'], 2) ?></small></span><b>→</b></a><?php endforeach; ?>
                <?php foreach ($pendingRentPayments as $payment): ?><a href="<?= h(page_url('operations', ['tab' => 'payments'])) ?>" class="alert-item"><span class="alert-dot amber"></span><span><strong>Tenant payment needs review</strong><small><?= h($payment['tenant_name']) ?> · <?= h($payment['property_title']) ?> · $<?= number_format((float) $payment['amount'], 2) ?></small></span><b>→</b></a><?php endforeach; ?>
                <?php if (!$overdueInvoices && !$pendingRentPayments): ?><p class="empty-state-small">Nothing needs immediate attention.</p><?php endif; ?>
            </section>
        </div>
    </section>
<?php elseif ($page === 'users'): ?>
    <section class="admin-content"><div class="admin-heading"><div><p class="eyebrow">PEOPLE & ACCESS</p><h1>User management</h1><p><?= count($userRows) ?> accounts. Archived users remain available in historical records.</p></div><details class="inline-create"><summary class="button button-dark">＋ Create user</summary><form method="post" action="<?= h(page_url('users')) ?>" class="contact-form server-form"><?= csrf_field() ?><input type="hidden" name="action" value="create_user"><label>Full name<input name="name" required></label><label>Email<input name="email" type="email" required></label><label>Role<select name="role"><option value="landlord">Landlord</option><option value="tenant">Tenant</option><option value="staff">Agency staff</option></select></label><label>Temporary password<input name="password" type="password" minlength="12" required><small>At least 12 characters</small></label><button class="button button-dark" type="submit">Create account</button></form></details></div>
        <div class="table-panel"><div class="table-toolbar"><label class="search-input"><span>⌕</span><input type="search" placeholder="Search name or email" data-table-search></label><div class="filter-tabs"><button class="filter-tab active" data-filter="all">All users</button><button class="filter-tab" data-filter="landlord">Landlords</button><button class="filter-tab" data-filter="tenant">Current tenants</button><button class="filter-tab" data-filter="applicant">Applicants</button></div></div>
            <div class="table-scroll"><table><thead><tr><th>Name</th><th>Role</th><th>Linked properties / active leases</th><th>Status</th><th>Joined</th><th>Account controls</th></tr></thead><tbody class="user-rows">
                <?php foreach ($userRows as $account): $userStatusClass = $account['status'] === 'active' ? 'status-active' : ($account['status'] === 'pending' ? 'status-pending' : 'status-suspended'); ?>
                    <tr data-role="<?= h($account['role']) ?>">
                        <td><div class="table-person"><span class="avatar"><?= h(strtoupper(substr($account['name'], 0, 2))) ?></span><span><strong><?= h($account['name']) ?></strong><small><?= h($account['email']) ?></small></span></div></td>
                        <td><?= h(ucwords(str_replace('_', ' ', $account['role']))) ?></td>
                        <td><?= h($account['property_names'] ?: '—') ?><small class="linked-record-count"><?= h($account['property_count']) ?> properties · <?= h($account['active_lease_count']) ?> active leases</small></td>
                        <td><span class="status-pill <?= h($userStatusClass) ?>"><?= h(ucfirst($account['status'])) ?></span></td>
                        <td><?= h(date('M j, Y', strtotime($account['joined_at']))) ?></td>
                        <td>
                            <?php if ($account['role'] !== 'super_admin' && $account['status'] !== 'archived'): ?>
                                <form method="post" action="<?= h(page_url('users')) ?>" class="inline-form admin-row-actions"><?= csrf_field() ?><input type="hidden" name="id" value="<?= h($account['id']) ?>"><input type="hidden" name="action" value="archive_user"><button class="small-action" type="submit" onclick="return confirm('Archive this account? Sign-in will be disabled and its listings hidden from public search. The <?= (int) $account['property_count'] ?> linked properties, <?= (int) $account['active_lease_count'] ?> active leases, and historical records will be retained.')">Delete account</button></form>
                                <details class="user-reset"><summary class="row-menu" title="Reset password">Reset password</summary><form method="post" action="<?= h(page_url('users')) ?>"><?= csrf_field() ?><input type="hidden" name="id" value="<?= h($account['id']) ?>"><input type="hidden" name="action" value="reset_password"><label>Temporary password<input name="password" type="password" minlength="12" required autocomplete="new-password"></label><small>At least 12 characters. Share securely.</small><button class="small-action" type="submit">Save password</button></form></details>
                                <?php if ($account['role'] === 'landlord' && $account['status'] === 'pending'): ?>
                                    <form method="post" action="<?= h(page_url('users')) ?>" class="inline-form admin-row-actions"><?= csrf_field() ?><input type="hidden" name="id" value="<?= h($account['id']) ?>"><input type="hidden" name="action" value="activate_user"><button class="row-menu" type="submit">Approve</button></form>
                                <?php elseif ($account['status'] === 'suspended'): ?>
                                    <form method="post" action="<?= h(page_url('users')) ?>" class="inline-form admin-row-actions"><?= csrf_field() ?><input type="hidden" name="id" value="<?= h($account['id']) ?>"><input type="hidden" name="action" value="activate_user"><button class="row-menu" type="submit">Reactivate</button></form>
                                <?php else: ?>
                                    <form method="post" action="<?= h(page_url('users')) ?>" class="inline-form admin-row-actions"><?= csrf_field() ?><input type="hidden" name="id" value="<?= h($account['id']) ?>"><input type="hidden" name="action" value="suspend_user"><button class="row-menu" type="submit" onclick="return confirm('Suspend this account?')">Suspend</button></form>
                                <?php endif; ?>
                            <?php else: ?>—<?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?><?php if (!$userRows): ?><tr><td colspan="6">No user accounts have been created yet.</td></tr><?php endif; ?>
            </tbody></table></div></div><div class="role-note"><span>ⓘ</span><p><strong>Safe account controls.</strong> Archived and suspended users lose access; applications, invoices, properties, and payment history remain in the database.</p></div>
    </section>
<?php elseif ($page === 'billing'): ?>
    <section class="admin-content">
        <div class="admin-heading"><div><p class="eyebrow">MONEY, MADE CLEAR</p><h1>Landlord billing</h1><p>Amounts and due dates are calculated from stored invoices and payments.</p></div><details class="inline-create"><summary class="button button-dark">＋ Create invoice</summary><form method="post" action="<?= h(page_url('billing')) ?>" class="contact-form server-form"><?= csrf_field() ?><input type="hidden" name="action" value="create_invoice"><label>Landlord<select name="landlord_id" required><option value="">Choose landlord</option><?php foreach ($activeLandlords as $landlord): ?><option value="<?= h($landlord['id']) ?>"><?= h($landlord['name']) ?></option><?php endforeach; ?></select></label><label>Plan / fee<input name="plan_name" value="Management"></label><label>Amount<input name="amount" type="number" step="0.01" min="0.01" required></label><label>Due date<input name="due_date" type="date" required></label><button class="button button-dark" type="submit">Save invoice</button></form></details></div>
        <div class="billing-summary"><article><span>Collected this month</span><strong>$<?= number_format($invoiceTotals['collected'], 2) ?></strong><small>Recorded payments this month</small></article><article><span>Total overdue</span><strong class="overdue-total">$<?= number_format($invoiceTotals['overdue'], 2) ?></strong><small>Past-due invoices</small></article><article><span>Due in next 7 days</span><strong>$<?= number_format($invoiceTotals['upcoming'], 2) ?></strong><small>Upcoming invoice balances</small></article></div>
        <form class="grace-notice grace-settings server-form" method="post" action="<?= h(page_url('billing')) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="update_billing_settings"><span>◷</span><p><strong>Listing visibility grace period</strong><small>Available property listings are hidden once their landlord invoice is more than the configured number of days overdue.</small></p><label class="grace-input">Days<input name="grace_days" type="number" min="0" max="60" value="<?= h($graceDays) ?>"></label><label class="toggle-label"><input type="checkbox" name="auto_hide" value="1" <?= $autoHide ? 'checked' : '' ?>> Auto-hide</label><button class="button button-outline button-small" type="submit">Save settings</button></form>
        <div class="table-panel"><div class="table-toolbar"><div><h2>Landlord invoices</h2><p>Payment history is preserved when a user is archived.</p></div><label class="search-input"><span>⌕</span><input type="search" placeholder="Search landlords or invoice" data-table-search></label></div>
            <div class="table-scroll"><table><thead><tr><th>Landlord / invoice</th><th>Properties</th><th>Plan / fee</th><th>Due date</th><th>Status</th><th>Grace period</th><th>Actions</th></tr></thead><tbody>
                <?php foreach ($invoiceRows as $invoice): $lateDays = max(0, (int) $invoice['overdue_days']); $invoiceIsOverdue = $invoice['status'] === 'due' && $lateDays > 0; $invoiceStatusClass = $invoice['status'] === 'paid' ? 'status-paid' : ($invoiceIsOverdue ? 'status-overdue' : 'status-due'); $invoiceStatusText = $invoice['status'] === 'paid' ? 'Paid' : ($invoiceIsOverdue ? 'Overdue' : 'Due soon'); ?>
                    <tr><td><div class="table-person"><span class="avatar"><?= h(strtoupper(substr($invoice['landlord_name'], 0, 2))) ?></span><span><strong><?= h($invoice['landlord_name']) ?></strong><small><?= h($invoice['reference']) ?> · <?= h($invoice['landlord_email']) ?></small></span></div></td><td><?= h($invoice['property_count']) ?> active properties</td><td>$<?= number_format((float) $invoice['amount'], 2) ?><small> / <?= h($invoice['plan_name']) ?></small></td><td><?= h(date('M j, Y', strtotime($invoice['due_date']))) ?></td><td><span class="status-pill <?= h($invoiceStatusClass) ?>"><?= h($invoiceStatusText) ?></span></td><td><span class="grace-count <?= $invoiceIsOverdue && $lateDays > $graceDays ? 'danger' : '' ?>"><?php if (!$invoiceIsOverdue): ?><?= $invoice['status'] === 'paid' ? '—' : 'Grace period not started' ?><?php elseif ($lateDays > $graceDays): ?><?= h($lateDays) ?> days overdue · listings hidden<?php else: ?>Grace period · <?= h($lateDays) ?> days overdue<?php endif; ?></span></td><td><form method="post" action="<?= h(page_url('billing')) ?>" class="billing-actions server-form"><?= csrf_field() ?><input type="hidden" name="id" value="<?= h($invoice['id']) ?>"><details class="reminder-details"><summary class="small-action">Remind</summary><div class="reminder-options"><input type="hidden" name="action" value="queue_reminder"><label><input type="checkbox" name="channels[]" value="email" checked> Email</label><label><input type="checkbox" name="channels[]" value="sms"> SMS</label><button class="small-action" type="submit">Queue reminder</button></div></details></form><?php if ($invoice['status'] === 'due'): ?><form method="post" action="<?= h(page_url('billing')) ?>" class="inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="record_payment"><input type="hidden" name="id" value="<?= h($invoice['id']) ?>"><button class="row-menu" type="submit" title="Record manual payment">✓</button></form><?php endif; ?></td></tr>
                <?php endforeach; ?><?php if (!$invoiceRows): ?><tr><td colspan="7">No invoices yet. Create an invoice to start the landlord billing ledger.</td></tr><?php endif; ?>
            </tbody></table></div>
        </div>
    </section>
<?php elseif ($page === 'operations'): ?>
    <section class="admin-content"><div class="admin-heading"><div><p class="eyebrow">THE DAY-TO-DAY</p><h1>Operations</h1><p>Manage properties, applications, and rent payments.</p></div></div>
        <div class="workspace-tabs"><a class="<?= $tab === 'listings' ? 'active' : '' ?>" href="<?= h(page_url('operations', ['tab' => 'listings'])) ?>">Listings <span><?= count($adminProperties) ?></span></a><a class="<?= $tab === 'applications' ? 'active' : '' ?>" href="<?= h(page_url('operations', ['tab' => 'applications'])) ?>">Applications <span class="tab-highlight"><?= count($applicationRows) ?></span></a><a class="<?= $tab === 'payments' ? 'active' : '' ?>" href="<?= h(page_url('operations', ['tab' => 'payments'])) ?>">Rent payments <span class="tab-highlight"><?= h($adminStats['tenant_payments']) ?></span></a></div>
        <?php if ($tab === 'applications'): ?>
            <div class="table-panel"><div class="table-toolbar"><div><h2>Rental applications</h2><p>Applicant details and private documents from MySQL.</p></div><label class="search-input"><span>⌕</span><input type="search" placeholder="Search applicants" data-table-search></label></div><div class="table-scroll"><table><thead><tr><th>Applicant</th><th>Property</th><th>Submitted</th><th>Source of income</th><th>Income / month</th><th>Documents</th><th>Status</th><th>Review</th></tr></thead><tbody>
                <?php foreach ($applicationRows as $application): $applicationStatusClass = $application['status'] === 'approved' ? 'status-active' : ($application['status'] === 'declined' ? 'status-overdue' : ($application['status'] === 'in_review' ? 'status-due' : 'status-pending')); ?>
                    <tr><td><div class="table-person"><span class="avatar"><?= h(strtoupper(substr($application['first_name'], 0, 1) . substr($application['last_name'], 0, 1))) ?></span><span><strong><?= h($application['first_name'] . ' ' . $application['last_name']) ?></strong><small><?= h($application['email']) ?></small></span></div></td><td><?= h($application['property_title']) ?></td><td><?= h(date('M j, Y', strtotime($application['submitted_at']))) ?></td><td><?= h($application['income_source'] ?: 'Not provided') ?></td><td><?= $application['monthly_income'] === null ? '—' : '$' . number_format((float) $application['monthly_income'], 2) ?></td><td><?php foreach ($documentRows as $document): if ((int) $document['application_id'] === (int) $application['id']): ?><a class="doc-link" href="<?= h(page_url('document', ['id' => $document['id']])) ?>"><?= h(ucfirst($document['document_type'])) ?> ↗</a> <?php endif; endforeach; ?></td><td><span class="status-pill <?= h($applicationStatusClass) ?>"><?= h(ucwords(str_replace('_', ' ', $application['status']))) ?></span></td><td><?php if (in_array($application['status'], ['pending', 'in_review'], true)): ?><form method="post" action="<?= h(page_url('operations', ['tab' => 'applications'])) ?>" class="inline-form admin-row-actions"><?= csrf_field() ?><input type="hidden" name="action" value="review_application"><input type="hidden" name="id" value="<?= h($application['id']) ?>"><button class="small-action" type="submit" name="status" value="approved">Approve</button><button class="row-menu" type="submit" name="status" value="declined" title="Decline">×</button></form><?php elseif ($application['status'] === 'approved'): ?><form method="post" action="<?= h(page_url('operations', ['tab' => 'applications'])) ?>" class="inline-form admin-row-actions"><?= csrf_field() ?><input type="hidden" name="action" value="review_application"><input type="hidden" name="id" value="<?= h($application['id']) ?>"><button class="small-action" type="submit" name="status" value="declined" onclick="return confirm('Decline this approved application? If no other approved application or active lease exists, the property will return to Find a Home.')">Release reservation</button></form><?php else: ?>—<?php endif; ?></td></tr>
                <?php endforeach; ?><?php if (!$applicationRows): ?><tr><td colspan="8">No rental applications have been submitted yet.</td></tr><?php endif; ?>
            </tbody></table></div></div>
        <?php elseif ($tab === 'payments'): ?>
            <section class="tenant-lease-create"><div><p class="eyebrow">TENANT ACCOUNT SETUP</p><h2>Link an active tenant to a rental</h2><p>Only active tenant accounts can access rent balances and submit payment references.</p></div><details class="inline-create"><summary class="button button-dark">＋ Create tenancy</summary><form method="post" action="<?= h(page_url('operations', ['tab' => 'payments'])) ?>" class="contact-form server-form"><?= csrf_field() ?><input type="hidden" name="action" value="create_lease"><label>Tenant account<select name="tenant_user_id" required><option value="">Choose tenant</option><?php foreach ($activeTenantUsers as $tenant): ?><option value="<?= h($tenant['id']) ?>"><?= h($tenant['name']) ?> · <?= h($tenant['email']) ?></option><?php endforeach; ?></select></label><label>Available or reserved property<select name="property_id" required><option value="">Choose property</option><?php foreach ($availableProperties as $property): ?><option value="<?= h($property['id']) ?>"><?= h($property['title']) ?> · <?= h(ucfirst($property['status'])) ?> · <?= h($property['currency_code']) ?> <?= number_format((float) $property['monthly_rent'], 2) ?>/mo</option><?php endforeach; ?></select></label><label>Tenancy start date<input name="start_date" type="date" max="<?= h(date('Y-m-d')) ?>" value="<?= h(date('Y-m-d')) ?>" required></label><button class="button button-dark" type="submit">Create active tenancy</button></form></details></section>
            <div class="table-panel"><div class="table-toolbar"><div><h2>Tenant payment submissions</h2><p>Confirm a reference only after checking the M-Pesa or bank receipt.</p></div><label class="search-input"><span>⌕</span><input type="search" placeholder="Search tenant, property, or reference" data-table-search></label></div><div class="table-scroll"><table><thead><tr><th>Tenant</th><th>Property</th><th>Period</th><th>Amount</th><th>Method / reference</th><th>Status</th><th>Submitted</th><th>Review</th></tr></thead><tbody>
                <?php foreach ($tenantPaymentRows as $payment): $tenantPaymentStatusClass = $payment['status'] === 'confirmed' ? 'status-paid' : ($payment['status'] === 'rejected' ? 'status-overdue' : 'status-pending'); ?>
                    <tr><td><strong><?= h($payment['tenant_name']) ?></strong><small><?= h($payment['tenant_email']) ?></small></td><td><?= h($payment['property_title']) ?></td><td><?= h(date('M Y', strtotime($payment['payment_period']))) ?></td><td><?= currency_amount_markup((float) $payment['amount'], $payment['currency_code'], $payment['display_currency'], $exchangeRateSnapshot) ?></td><td><?= h($payment['payment_method'] === 'mpesa' ? 'M-Pesa' : 'Bank transfer') ?><small><?= h($payment['payment_reference']) ?></small></td><td><span class="status-pill <?= h($tenantPaymentStatusClass) ?>"><?= h(ucfirst($payment['status'])) ?></span><?php if ($payment['review_note'] !== ''): ?><small><?= h($payment['review_note']) ?></small><?php endif; ?></td><td><?= h(date('M j, Y', strtotime($payment['submitted_at']))) ?></td><td><?php if ($payment['status'] === 'pending'): ?><form method="post" action="<?= h(page_url('operations', ['tab' => 'payments'])) ?>" class="tenant-payment-review server-form"><?= csrf_field() ?><input type="hidden" name="action" value="review_tenant_payment"><input type="hidden" name="id" value="<?= h($payment['id']) ?>"><input name="review_note" maxlength="255" placeholder="Rejection reason if declined"><button class="small-action" type="submit" name="status" value="confirmed">Confirm</button><button class="row-menu" type="submit" name="status" value="rejected">Reject</button></form><?php else: ?>Reviewed<?php endif; ?></td></tr>
                <?php endforeach; ?><?php if (!$tenantPaymentRows): ?><tr><td colspan="8">No tenant payment references have been submitted yet.</td></tr><?php endif; ?>
            </tbody></table></div></div>
        <?php else: ?>
            <div class="table-panel"><div class="table-toolbar"><div><h2>Property listings</h2><p>Property status and details are stored in the database.</p></div><label class="search-input"><span>⌕</span><input type="search" placeholder="Search properties" data-table-search></label></div><div class="table-scroll"><table><thead><tr><th>Property</th><th>Owner</th><th>Type</th><th>Monthly rent</th><th>Status</th><th>Updated</th><th>Actions</th></tr></thead><tbody>
                <?php foreach ($adminProperties as $property): $propertyStatusClass = $property['status'] === 'available' ? 'status-active' : ($property['status'] === 'rented' ? 'status-rented' : ($property['status'] === 'reserved' ? 'status-due' : 'status-pending')); ?>
                    <tr><td><div class="table-person"><span class="property-thumb property-thumb-gallery photo-gallery-grid" data-photo-count="<?= count($property['photos']) ?>"><?php foreach ($property['photos'] as $photoIndex => $photo): ?><span class="photo-gallery-item"><img src="<?= h($photo) ?>" alt="<?= h($property['title']) ?> photo <?= $photoIndex + 1 ?> of <?= count($property['photos']) ?>" loading="lazy"></span><?php endforeach; ?></span><span><strong><?= h($property['title']) ?></strong><small><?= h($property['neighborhood'] . ', ' . $property['city']) ?></small><small>Services: <?= h($property['service_summary'] ?: 'None added') ?></small></span></div></td><td><?= h($property['owner_name'] ?: 'Unassigned') ?></td><td><?= h(ucfirst($property['property_type'])) ?> · <?= h($property['bedrooms']) ?> bed</td><td><?= currency_amount_markup((float) $property['monthly_rent'], $property['currency_code'], $property['display_currency'], $exchangeRateSnapshot) ?></td><td><span class="status-pill <?= h($propertyStatusClass) ?>"><?= h(ucfirst($property['status'])) ?></span></td><td><?= h(date('M j, Y', strtotime($property['updated_at']))) ?></td><td><a class="small-action" href="<?= h(page_url('property-edit', ['id' => $property['id']])) ?>">Edit details</a></td></tr>
                <?php endforeach; ?><?php if (!$adminProperties): ?><tr><td colspan="7">No properties yet. Landlords can add listings from their portal.</td></tr><?php endif; ?>
            </tbody></table></div></div>
        <?php endif; ?>
    </section>
<?php endif; ?>

<?php if (!$isAdmin): ?>
    <footer class="site-footer"><div class="footer-main"><div class="footer-brand"><a class="brand" href="<?= h(page_url('home')) ?>"><span class="brand-mark">h<span>·</span></span><span>haven<span class="brand-and">&</span>key</span></a><p>Thoughtful homes. Honest advice.<br>A good place to begin.</p><a href="mailto:hello@havenandkey.example">hello@havenandkey.example</a><small>Westlands, Nairobi<br>Mon–Fri, 9am–5pm</small></div>
        <?php if ($isLandlordWorkspace): ?><div><strong>Your workspace</strong><a href="<?= h(page_url('landlord')) ?>">All properties</a><a href="<?= h(page_url('landlord')) ?>#applications">Applications</a><a href="<?= h(page_url('landlord')) ?>#contracts">Lease contracts</a><a href="<?= h(page_url('landlord')) ?>#landlord-maintenance">Maintenance</a></div><div><strong>Account</strong><a href="<?= h(page_url('notifications')) ?>">Notifications</a><?php if ($page === 'landlord-property' && $landlordProperty): ?><a href="<?= h(page_url('property-edit', ['id' => $landlordProperty['id']])) ?>">Edit details</a><?php elseif ($page === 'property-edit' && $editProperty): ?><a href="<?= h(page_url('property-edit', ['id' => $editProperty['id']])) ?>">Edit details</a><?php endif; ?></div><div><strong>Support</strong><a href="<?= h(page_url('about')) ?>">Contact our team</a></div>
        <?php else: ?><div><strong>Find a home</strong><a href="<?= h(page_url('rentals')) ?>">Browse rentals</a><a href="<?= h(page_url('rentals')) ?>">Neighborhood guide</a><a href="<?= h(page_url('application')) ?>">Apply online</a></div><div><strong>For owners</strong><a href="<?= h(page_url('landlords')) ?>">Property management</a><a href="<?= h(page_url('landlords')) ?>">List your property</a><a href="<?= h(page_url('landlords')) ?>">Owner resources</a></div><div><strong>Here to help</strong><a href="<?= h(page_url('support')) ?>">Tenant support</a><a href="<?= h(page_url('about')) ?>">About us</a><a href="<?= h(page_url('about')) ?>">Contact</a></div><?php endif; ?>
        </div><div class="footer-bottom"><span>© 2026 Haven & Key. Made with care.</span><div><a href="#">Privacy</a><a href="#">Terms</a><?php if ($isLandlordWorkspace): ?><a href="<?= h(page_url('landlord')) ?>">Landlord workspace</a><?php else: ?><a href="<?= h(page_url('admin')) ?>">Staff login</a><?php endif; ?></div><span>Finding your place, together. ↗</span></div></footer>
<?php else: ?>
        </main>
    </div>
<?php endif; ?>

<div class="modal-backdrop" id="enquiry-modal"><div class="modal" role="dialog" aria-modal="true" aria-labelledby="enquiry-title"><button class="modal-close" type="button" aria-label="Close">×</button><p class="eyebrow"><?= h($selectedProperty['name'] ?? 'Property enquiry') ?></p><h2 id="enquiry-title">Let’s talk about it.</h2><form class="contact-form server-form" method="post" action="<?= h(page_url('property', ['id' => $selectedProperty['id'] ?? 0])) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="property_enquiry"><input type="hidden" name="property_id" value="<?= h($selectedProperty['id'] ?? 0) ?>"><label>Your name<input name="name" required placeholder="Full name"></label><label>Email address<input name="email" required type="email" placeholder="you@email.com"></label><label>Phone<input name="phone" type="tel" placeholder="Optional"></label><label>Message<textarea name="message" rows="3" placeholder="I’d like to know more about..."></textarea></label><button class="button button-dark" type="submit">Send enquiry <span>↗</span></button></form></div></div>
<div class="toast" role="status" aria-live="polite"></div>
<?php if (in_array($page, ['rentals', 'property'], true)): ?><script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script><?php endif; ?>
<script src="assets/js/app.js?v=<?= h((string) filemtime(__DIR__ . '/assets/js/app.js')) ?>"></script>
</body>
</html>
