<?php
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, X-Webhook-Signature");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }

// ==========================================================
// 1. MERCHANT & GATEWAY SETTINGS (Yahan apni UPI ID dalo)
// ==========================================================
$MERCHANT_VPA        = "crestaflame@okbizaxis"; // <-- Apna Verified Merchant UPI ID dalo
$MERCHANT_TRADE_NAME = "CRESTAFLAME STORE";
$QR_VALID_SECONDS    = 300;                     // 5 Minutes = 300 Seconds
$WEBHOOK_SECRET      = "CHANGE_SECRET_KEY_123";

// Server-Side Plans (Price server par lock rahega)
$PLANS = [
    "p1" => ["coins" => 100,  "label" => "100 Crystal Coins",  "inr" => 59.00],
    "p2" => ["coins" => 250,  "label" => "250 Crystal Coins",  "inr" => 99.00],
    "p3" => ["coins" => 500,  "label" => "500 Crystal Coins",  "inr" => 179.00],
    "p4" => ["coins" => 1200, "label" => "1200 Crystal Coins", "inr" => 359.00],
    "p5" => ["coins" => 2500, "label" => "2500 Crystal Coins", "inr" => 699.00]
];

$FX_RATES = [
    "INR" => 1.00,
    "USD" => 0.012,
    "EUR" => 0.011,
    "BDT" => 1.42,
    "PKR" => 3.32
];

// ==========================================================
// 2. SQLITE DATABASE (Termux me bina MySQL ke turant chalega)
// ==========================================================
$pdo = new PDO("sqlite:" . __DIR__ . "/gateway_orders.sqlite");
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$pdo->exec("CREATE TABLE IF NOT EXISTS gateway_orders (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    session_token TEXT NOT NULL UNIQUE,
    order_ref TEXT NOT NULL UNIQUE,
    currency TEXT NOT NULL,
    edition TEXT NOT NULL,
    username TEXT NOT NULL,
    authme_password TEXT NOT NULL,
    coins INTEGER NOT NULL,
    amount_inr REAL NOT NULL,
    amount_display REAL NOT NULL,
    expires_at INTEGER NOT NULL,
    status TEXT NOT NULL DEFAULT 'PENDING',
    utr_or_txid TEXT DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
)");

$rawBody = file_get_contents("php://input");
$input   = json_decode($rawBody, true) ?: [];
$action  = $_GET['action'] ?? ($input['action'] ?? '');

// --- ACTION 1: CREATE 5-MIN DYNAMIC QR SESSION ---
if ($action === 'create_checkout') {
    $planId   = trim($input['plan_id'] ?? '');
    $currency = strtoupper(trim($input['currency'] ?? 'INR'));
    $edition  = trim($input['edition'] ?? 'Java');
    $username = trim($input['username'] ?? '');
    $password = trim($input['authme_password'] ?? '');

    if (!isset($PLANS[$planId]) || !isset($FX_RATES[$currency])) {
        echo json_encode(["status" => "error", "message" => "Invalid Plan or Currency!"]);
        exit;
    }
    if ($username === '' || $password === '') {
        echo json_encode(["status" => "error", "message" => "Username aur AuthMe Password dono zaroori hain!"]);
        exit;
    }

    $plan         = $PLANS[$planId];
    $displayAmt   = round($plan['inr'] * $FX_RATES[$currency], 2);
    $sessionToken = bin2hex(random_bytes(16));
    $orderRef     = "CF" . time() . rand(100, 999);
    $expiresAt    = time() + $QR_VALID_SECONDS;

    $stmt = $pdo->prepare("INSERT INTO gateway_orders 
        (session_token, order_ref, currency, edition, username, authme_password, coins, amount_inr, amount_display, expires_at) 
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->execute([
        $sessionToken, $orderRef, $currency, $edition,
        $username, $password, $plan['coins'], $plan['inr'], $displayAmt, $expiresAt
    ]);

    $upiUri = "upi://pay?pa=" . rawurlencode($MERCHANT_VPA)
            . "&pn=" . rawurlencode($MERCHANT_TRADE_NAME)
            . "&am=" . number_format($plan['inr'], 2, '.', '')
            . "&cu=INR"
            . "&tr=" . rawurlencode($orderRef);

    echo json_encode([
        "status"        => "success",
        "session_token" => $sessionToken,
        "order_ref"     => $orderRef,
        "currency"      => $currency,
        "amount"        => number_format($displayAmt, 2, '.', ''),
        "coins"         => $plan['coins'],
        "plan_label"    => $plan['label'],
        "upi_uri"       => $upiUri,
        "merchant_vpa"  => $MERCHANT_VPA,
        "expires_in"    => $QR_VALID_SECONDS
    ]);
    exit;
}

// --- ACTION 2: VERIFY UTR / TRANSACTION ID (Within 5 Mins) ---
if ($action === 'submit_reference') {
    $token = trim($input['session_token'] ?? '');
    $refId = trim($input['reference_id'] ?? '');

    $stmt = $pdo->prepare("SELECT * FROM gateway_orders WHERE session_token = ? LIMIT 1");
    $stmt->execute([$token]);
    $ord = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$ord) {
        echo json_encode(["status" => "error", "message" => "Invalid Session Token!"]);
        exit;
    }
    if ($ord['status'] !== 'PENDING') {
        echo json_encode(["status" => "error", "message" => "Ye session pehle hi submit ho chuka hai!"]);
        exit;
    }
    if (time() > (int)$ord['expires_at']) {
        $pdo->prepare("UPDATE gateway_orders SET status = 'EXPIRED' WHERE id = ?")->execute([$ord['id']]);
        echo json_encode(["status" => "error", "message" => "5-Minute QR Expire ho gaya! Naya QR generate karo."]);
        exit;
    }
    if (strlen($refId) < 8) {
        echo json_encode(["status" => "error", "message" => "Valid 12-Digit UTR / Transaction ID dalo!"]);
        exit;
    }

    $dup = $pdo->prepare("SELECT id FROM gateway_orders WHERE utr_or_txid = ? LIMIT 1");
    $dup->execute([$refId]);
    if ($dup->fetch()) {
        echo json_encode(["status" => "error", "message" => "Ye UTR pehle se use ho chuka hai!"]);
        exit;
    }

    $pdo->prepare("UPDATE gateway_orders SET status = 'SUBMITTED', utr_or_txid = ? WHERE id = ?")
        ->execute([$refId, $ord['id']]);

    echo json_encode([
        "status"  => "success",
        "message" => "Order " . $ord['order_ref'] . " Verified! Owner UPI app me UTR check karke " . $ord['coins'] . " Coins de dega."
    ]);
    exit;
}

// --- ACTION 3: BANK WEBHOOK AUTO-APPROVE ---
if ($action === 'merchant_webhook') {
    $sig = $_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] ?? '';
    if (!hash_equals(hash_hmac('sha256', $rawBody, $WEBHOOK_SECRET), $sig)) {
        http_response_code(401);
        echo json_encode(["status" => "error", "message" => "Invalid Signature"]);
        exit;
    }
    $orderRef = trim($input['order_ref'] ?? '');
    $bankUtr  = trim($input['utr'] ?? '');
    $pdo->prepare("UPDATE gateway_orders SET status = 'PAID_VERIFIED', utr_or_txid = ? WHERE order_ref = ? AND status = 'PENDING'")
        ->execute([$bankUtr, $orderRef]);
    echo json_encode(["status" => "success"]);
    exit;
}

echo json_encode(["status" => "online", "message" => "Crestaflame Gateway PHP Server Running"]);
?>
