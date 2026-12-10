<?php
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, X-Webhook-Signature");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }

// ==========================================================
// 1. MYSQL & SECURITY CONFIG
// ==========================================================
$DB_HOST = "127.0.0.1";
$DB_NAME = "crestaflame_store";
$DB_USER = "root";
$DB_PASS = "";

$MERCHANT_VPA        = "crestaflame@okbizaxis"; // <-- Apna Merchant UPI ID dalo
$MERCHANT_TRADE_NAME = "CRESTAFLAME STORE";
$QR_VALID_SECONDS    = 300;                     // 5 Minutes
$BANK_SECRET_TOKEN   = "CF_BANK_SECRET_998877";   // <-- Bank SMS Forwarder / Webhook Secret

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

try {
    $pdo = new PDO(
        "mysql:host=$DB_HOST;dbname=$DB_NAME;charset=utf8mb4",
        $DB_USER,
        $DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (PDOException $e) {
    echo json_encode(["status" => "error", "message" => "Database Error: " . $e->getMessage()]);
    exit;
}

// Table for confirmed bank credits (Bank SMS / Merchant Webhook se aayega)
$pdo->exec("CREATE TABLE IF NOT EXISTS `bank_verified_utrs` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `utr` VARCHAR(32) NOT NULL UNIQUE,
  `amount` DECIMAL(10,2) NOT NULL,
  `used_by_order` VARCHAR(32) DEFAULT NULL,
  `received_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

$rawBody = file_get_contents("php://input");
$input   = json_decode($rawBody, true) ?: [];
$action  = $_GET['action'] ?? ($input['action'] ?? '');

// ==========================================================
// HELPER: STRICT REAL UTR VALIDATOR (Blocks Fake Copy-Paste)
// ==========================================================
function isPlausibleUtr($utr) {
    // Must be exact 12 digits for Indian UPI UTR
    if (!preg_match('/^[0-9]{12}$/', $utr)) {
        return false;
    }
    // Block repeated digits like 000000000000, 111111111111
    if (preg_match('/^(\d)\1{11}$/', $utr)) {
        return false;
    }
    // Block sequential fake numbers like 123456789012
    $blocked = ['123456789012', '012345678901', '987654321098', '123456123456'];
    if (in_array($utr, $blocked, true)) {
        return false;
    }
    return true;
}

// ==========================================================
// ACTION 1: CREATE CHECKOUT SESSION
// ==========================================================
if ($action === 'create_checkout') {
    $planId   = trim($input['plan_id'] ?? '');
    $currency = strtoupper(trim($input['currency'] ?? 'INR'));
    $edition  = ($input['edition'] ?? 'Java') === 'Bedrock' ? 'Bedrock' : 'Java';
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

    $stmt = $pdo->prepare("INSERT INTO player_orders 
        (session_token, order_ref, edition, player_username, authme_password, plan_id, coins, currency, amount_inr, amount_display, status, expires_at) 
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'PENDING', ?)");
    $stmt->execute([
        $sessionToken, $orderRef, $edition, $username, $password,
        $planId, $plan['coins'], $currency, $plan['inr'], $displayAmt, $expiresAt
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

// ==========================================================
// ACTION 2: BANK SMS / WEBHOOK RECEIVER (Records Real Credits)
// Jab phone par Bank Credit SMS ya Merchant Webhook aayega,
// wo asli UTR aur Amount is table me save karega.
// ==========================================================
if ($action === 'bank_credit_hook') {
    $secret = trim($input['secret'] ?? ($_GET['secret'] ?? ''));
    if (!hash_equals($BANK_SECRET_TOKEN, $secret)) {
        http_response_code(401);
        echo json_encode(["status" => "error", "message" => "Unauthorized"]);
        exit;
    }

    $utr    = trim($input['utr'] ?? '');
    $amount = (float)($input['amount'] ?? 0);

    if (!isPlausibleUtr($utr) || $amount <= 0) {
        echo json_encode(["status" => "error", "message" => "Invalid UTR or Amount"]);
        exit;
    }

    $ins = $pdo->prepare("INSERT IGNORE INTO bank_verified_utrs (utr, amount) VALUES (?, ?)");
    $ins->execute([$utr, $amount]);
    echo json_encode(["status" => "success", "message" => "Bank credit recorded"]);
    exit;
}

// ==========================================================
// ACTION 3: VERIFY PAYMENT (Fixes Copy-Paste Without Payment Bug)
// ==========================================================
if ($action === 'submit_reference') {
    $token = trim($input['session_token'] ?? '');
    $utr   = trim($input['reference_id'] ?? '');

    // 1. Block copied UPI IDs, order refs, or fake patterns
    if (stripos($utr, '@') !== false || stripos($utr, 'CF') !== false || !isPlausibleUtr($utr)) {
        echo json_encode([
            "status"  => "error",
            "message" => "Invalid UTR! UPI ID ya Order Ref paste mat karo—payment ke baad ka asli 12-digit UTR number dalo."
        ]);
        exit;
    }

    $stmt = $pdo->prepare("SELECT * FROM player_orders WHERE session_token = ? LIMIT 1");
    $stmt->execute([$token]);
    $ord = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$ord) {
        echo json_encode(["status" => "error", "message" => "Invalid Session! Dobara QR generate karo."]);
        exit;
    }
    if ($ord['status'] !== 'PENDING') {
        echo json_encode(["status" => "error", "message" => "Ye order pehle hi process ho chuka hai!"]);
        exit;
    }
    if (time() > (int)$ord['expires_at']) {
        $pdo->prepare("UPDATE player_orders SET status = 'EXPIRED' WHERE id = ?")->execute([$ord['id']]);
        echo json_encode(["status" => "error", "message" => "5-Minute QR Expire ho gaya! Payment reject."]);
        exit;
    }

    // 2. Check duplicate UTR across all orders
    $dup = $pdo->prepare("SELECT id FROM player_orders WHERE utr_or_txid = ? LIMIT 1");
    $dup->execute([$utr]);
    if ($dup->fetch()) {
        echo json_encode(["status" => "error", "message" => "Ye UTR number pehle se kisi order me use ho chuka hai!"]);
        exit;
    }

    // 3. Check if Bank SMS / Merchant Webhook already confirmed this UTR & Amount
    $bankStmt = $pdo->prepare("SELECT * FROM bank_verified_utrs WHERE utr = ? AND used_by_order IS NULL LIMIT 1");
    $bankStmt->execute([$utr]);
    $bankTx = $bankStmt->fetch(PDO::FETCH_ASSOC);

    if ($bankTx && (float)$bankTx['amount'] >= (float)$ord['amount_inr']) {
        // REAL PAYMENT CONFIRMED BY BANK!
        $pdo->beginTransaction();
        $pdo->prepare("UPDATE player_orders SET status = 'PAID_VERIFIED', utr_or_txid = ? WHERE id = ?")
            ->execute([$utr, $ord['id']]);
        $pdo->prepare("UPDATE bank_verified_utrs SET used_by_order = ? WHERE id = ?")
            ->execute([$ord['order_ref'], $bankTx['id']]);
        $pdo->commit();

        echo json_encode([
            "status"       => "success",
            "verified"     => true,
            "order_status" => "PAID_VERIFIED",
            "message"      => "Payment Verified by Bank! " . $ord['coins'] . " Crystal Coins confirmed for " . $ord['player_username'] . "."
        ]);
        exit;
    }

    // 4. If Bank Hook hasn't fired yet, DO NOT mark as PAID! Mark as SUBMITTED (Unverified)
    $pdo->prepare("UPDATE player_orders SET status = 'SUBMITTED', utr_or_txid = ? WHERE id = ?")
        ->execute([$utr, $ord['id']]);

    echo json_encode([
        "status"       => "success",
        "verified"     => false,
        "order_status" => "SUBMITTED",
        "message"      => "UTR Record ho gaya, lekin abhi Bank me payment confirm nahi hui hai. Owner UPI app me UTR check karke approve karega."
    ]);
    exit;
}

echo json_encode(["status" => "online", "message" => "Crestaflame Secure Server Active"]);
?>
