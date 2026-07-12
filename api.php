<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/wechat_pay.php';

function input_string(array $data, string $key): string { return is_string($data[$key] ?? null) ? trim($data[$key]) : ''; }
function require_order(PDO $pdo, string $orderNo, string $token): array {
    $statement = $pdo->prepare('SELECT * FROM orders WHERE order_no = :order_no AND access_token_hash = :access_token');
    $statement->execute([':order_no' => $orderNo, ':access_token' => opaque_hash($token)]);
    $order = $statement->fetch();
    if (!$order) { json_response(['ok' => false, 'message' => '订单不存在或访问凭证无效。'], 404); }
    return $order;
}
try {
    $action = (string)($_GET['action'] ?? ''); $method = $_SERVER['REQUEST_METHOD'] ?? 'GET'; $pdo = database();
    if ($action === 'create_order' && $method === 'POST') {
        $orderNo = 'ES' . gmdate('YmdHis') . strtoupper(bin2hex(random_bytes(4))); $accessToken = random_token(); $price = max(1, (int)(getenv('PRODUCT_PRICE_FEN') ?: 100));
        $statement = $pdo->prepare('INSERT INTO orders (order_no, access_token_hash, amount_fen, state, created_at) VALUES (:order_no, :access_token_hash, :amount_fen, \'pending\', :created_at)');
        $statement->execute([':order_no' => $orderNo, ':access_token_hash' => opaque_hash($accessToken), ':amount_fen' => $price, ':created_at' => now()]);
        $provider = getenv('PAYMENT_PROVIDER') ?: 'wechat';
        $paymentUrl = $provider === 'wechat' ? wechat_native_order($orderNo, $price) : '';
        json_response(['ok' => true, 'order_no' => $orderNo, 'access_token' => $accessToken, 'amount_fen' => $price, 'payment_provider' => $provider, 'payment_url' => $paymentUrl, 'checkout_url' => 'checkout.html?order=' . rawurlencode($orderNo) . '&token=' . rawurlencode($accessToken)]);
    }
    if ($action === 'order_status' && $method === 'GET') {
        $order = require_order($pdo, trim((string)($_GET['order'] ?? '')), trim((string)($_GET['token'] ?? '')));
        json_response(['ok' => true, 'state' => $order['state'], 'amount_fen' => (int)$order['amount_fen'], 'demo_enabled' => app_env() === 'development' && (getenv('PAYMENT_PROVIDER') ?: '') === 'mock']);
    }
    if ($action === 'demo_pay' && $method === 'POST') {
        if (app_env() !== 'development' || (getenv('PAYMENT_PROVIDER') ?: '') !== 'mock') { json_response(['ok' => false, 'message' => '模拟支付仅在开发环境可用。'], 403); }
        $data = request_data(); $pdo->beginTransaction(); $order = require_order($pdo, input_string($data, 'order_no'), input_string($data, 'access_token'));
        if ($order['state'] === 'pending') { $statement = $pdo->prepare('UPDATE orders SET state = \'paid\', transaction_id = :transaction_id, paid_at = :paid_at WHERE id = :id'); $statement->execute([':transaction_id' => 'MOCK' . strtoupper(bin2hex(random_bytes(8))), ':paid_at' => now(), ':id' => $order['id']]); }
        $pdo->commit(); json_response(['ok' => true, 'state' => 'paid']);
    }
    if ($action === 'wechat_notify' && $method === 'POST') {
        $transaction = verify_wechat_notification(file_get_contents('php://input') ?: '');
        $orderNo = (string)($transaction['out_trade_no'] ?? ''); $transactionId = (string)($transaction['transaction_id'] ?? ''); $amount = (int)($transaction['amount']['total'] ?? 0);
        $pdo->exec('BEGIN IMMEDIATE'); $find = $pdo->prepare('SELECT * FROM orders WHERE order_no = :order_no'); $find->execute([':order_no' => $orderNo]); $order = $find->fetch();
        if (!$order || (int)$order['amount_fen'] !== $amount) { $pdo->rollBack(); json_response(['code' => 'FAIL', 'message' => '订单校验失败'], 400); }
        if ($order['state'] === 'pending') { $update = $pdo->prepare('UPDATE orders SET state = \'paid\', transaction_id = :transaction_id, paid_at = :paid_at WHERE id = :id'); $update->execute([':transaction_id' => $transactionId, ':paid_at' => now(), ':id' => $order['id']]); }
        $pdo->commit(); json_response(['code' => 'SUCCESS', 'message' => '成功']);
    }
    if ($action === 'activate' && $method === 'POST') {
        $data = request_data(); $orderNo = input_string($data, 'order_no'); $token = input_string($data, 'access_token'); $name = input_string($data, 'name'); $identity = input_string($data, 'id_card');
        if (!valid_name($name) || !valid_identity($identity)) { json_response(['ok' => false, 'message' => '请填写真实姓名和有效身份证号。'], 422); }
        $pdo->exec('BEGIN IMMEDIATE'); $order = require_order($pdo, $orderNo, $token);
        if ($order['state'] !== 'paid') { $pdo->rollBack(); json_response(['ok' => false, 'message' => '订单尚未支付成功或已开通。'], 409); }
        $hash = identity_hash($identity); $last6Hash = identity_last6_hash($identity); $findUser = $pdo->prepare('SELECT * FROM users WHERE identity_hash = :identity_hash'); $findUser->execute([':identity_hash' => $hash]); $user = $findUser->fetch(); $created = false;
        if (!$user) {
            $examNo = generate_exam_no($pdo);
            $insert = $pdo->prepare('INSERT INTO users (name, identity_hash, identity_last6_hash, exam_no, remaining_uses, created_at, updated_at) VALUES (:name, :identity_hash, :identity_last6_hash, :exam_no, 5, :created_at, :updated_at)');
            $insert->execute([':name' => $name, ':identity_hash' => $hash, ':identity_last6_hash' => $last6Hash, ':exam_no' => $examNo, ':created_at' => now(), ':updated_at' => now()]); $userId = (int)$pdo->lastInsertId(); $created = true;
        } else {
            if (!hash_equals($user['name'], $name)) { $pdo->rollBack(); json_response(['ok' => false, 'message' => '该身份证号已绑定其他姓名，无法开通。'], 409); }
            $userId = (int)$user['id']; $examNo = $user['exam_no'] ?: generate_exam_no($pdo);
            $update = $pdo->prepare('UPDATE users SET exam_no = :exam_no, identity_last6_hash = :identity_last6_hash, remaining_uses = remaining_uses + 5, updated_at = :updated_at WHERE id = :id'); $update->execute([':exam_no' => $examNo, ':identity_last6_hash' => $last6Hash, ':updated_at' => now(), ':id' => $userId]);
        }
        $orderUpdate = $pdo->prepare('UPDATE orders SET state = \'activated\', user_id = :user_id, activated_at = :activated_at WHERE id = :id'); $orderUpdate->execute([':user_id' => $userId, ':activated_at' => now(), ':id' => $order['id']]);
        $log = $pdo->prepare('INSERT INTO usage_logs (user_id, change_amount, reason, order_id, created_at) VALUES (:user_id, 5, \'purchase\', :order_id, :created_at)'); $log->execute([':user_id' => $userId, ':order_id' => $order['id'], ':created_at' => now()]);
        $remaining = (int)$pdo->query('SELECT remaining_uses FROM users WHERE id = ' . $userId)->fetchColumn(); $pdo->commit(); json_response(['ok' => true, 'created' => $created, 'exam_no' => $examNo, 'remaining_uses' => $remaining]);
    }
    if ($action === 'login' && $method === 'POST') {
        $data = request_data(); $examNo = input_string($data, 'exam_no'); $last6 = input_string($data, 'id_last6');
        if (!valid_exam_no($examNo) || !valid_identity_last6($last6)) { json_response(['ok' => false, 'message' => '请输入 14 位准考证号和身份证后六位。'], 422); }
        $find = $pdo->prepare('SELECT * FROM users WHERE exam_no = :exam_no'); $find->execute([':exam_no' => $examNo]); $user = $find->fetch();
        if (!$user || !$user['identity_last6_hash'] || !hash_equals($user['identity_last6_hash'], opaque_hash(strtoupper($last6)))) { json_response(['ok' => false, 'message' => '准考证号或身份证后六位错误。'], 401); }
        $pdo->exec('BEGIN IMMEDIATE'); $decrement = $pdo->prepare('UPDATE users SET remaining_uses = remaining_uses - 1, updated_at = :updated_at WHERE id = :id AND remaining_uses > 0'); $decrement->execute([':updated_at' => now(), ':id' => $user['id']]);
        if ($decrement->rowCount() !== 1) { $pdo->rollBack(); json_response(['ok' => false, 'message' => '剩余次数不足，请购买后再登录。'], 403); }
        $token = random_token(); $expiry = gmdate('c', time() + 4 * 3600); $session = $pdo->prepare('INSERT INTO sessions (token_hash, user_id, expires_at, created_at) VALUES (:token_hash, :user_id, :expires_at, :created_at)'); $session->execute([':token_hash' => opaque_hash($token), ':user_id' => $user['id'], ':expires_at' => $expiry, ':created_at' => now()]);
        $log = $pdo->prepare('INSERT INTO usage_logs (user_id, change_amount, reason, created_at) VALUES (:user_id, -1, \'login\', :created_at)'); $log->execute([':user_id' => $user['id'], ':created_at' => now()]); $remaining = (int)$pdo->query('SELECT remaining_uses FROM users WHERE id = ' . (int)$user['id'])->fetchColumn(); $pdo->commit(); json_response(['ok' => true, 'session_token' => $token, 'remaining_uses' => $remaining]);
    }
    if ($action === 'session' && $method === 'GET') { $user = session_user(trim((string)($_GET['token'] ?? ''))); if (!$user) { json_response(['ok' => false, 'message' => '登录已失效。'], 401); } json_response(['ok' => true, 'name' => $user['name'], 'exam_no' => $user['exam_no'], 'remaining_uses' => (int)$user['remaining_uses']]); }
    json_response(['ok' => false, 'message' => '请求不存在。'], 404);
} catch (Throwable $exception) { error_log($exception->getMessage()); json_response(['ok' => false, 'message' => '服务器暂时不可用。'], 500); }
