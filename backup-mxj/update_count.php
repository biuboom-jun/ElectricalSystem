<?php
// 解决跨域+编码问题
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=utf-8");
error_reporting(0);

// 1. 接收前端参数（兼容 POST/GET，适配调试）
$name = trim($_REQUEST['name'] ?? '');
$idCard = trim($_REQUEST['idCard'] ?? '');

// 2. 基础验证
if (empty($name) || empty($idCard)) {
    echo json_encode(['code'=>400, 'msg'=>'姓名和身份证号不能为空']);
    exit;
}

// 3. 读取并解析 data.js（核心修复：兼容换行/空格）
$dataFile = __DIR__ . '/data.js';
if (!file_exists($dataFile)) {
    echo json_encode(['code'=>404, 'msg'=>'data.js文件不存在']);
    exit;
}

// 读取文件并清理多余空白字符（修复解析漏洞）
$jsContent = file_get_contents($dataFile);
$jsContent = preg_replace('/\s+/', ' ', $jsContent); // 把多个空格/换行换成单个空格

// 匹配 testData 数组（兼容 const/var，修复正则）
if (!preg_match('/(const|var) testData = (.*);/', $jsContent, $matches)) {
    echo json_encode(['code'=>500, 'msg'=>'data.js格式错误，未找到testData数组']);
    exit;
}

// 解析数组（强制转数组，避免解析失败）
$userList = json_decode($matches[2], true);
if (!is_array($userList) || count($userList) === 0) {
    echo json_encode(['code'=>500, 'msg'=>'data.js解析失败，数组为空']);
    exit;
}

// 4. 查找用户（修复匹配逻辑：严格去空格+统一小写）
$userIndex = -1;
$targetName = strtolower(trim($name));
$targetIdCard = trim($idCard);

foreach ($userList as $k => $v) {
    // 确保字段存在，避免 Undefined index 错误
    $userName = strtolower(trim($v['name'] ?? ''));
    $userIdCard = trim($v['idCard'] ?? '');
    
    // 严格匹配
    if ($userName === $targetName && $userIdCard === $targetIdCard) {
        $userIndex = $k;
        break;
    }
}

// 5. 验证用户是否存在
if ($userIndex === -1) {
    echo json_encode(['code'=>404, 'msg'=>'姓名或身份证号错误，请检查后重试！']);
    exit;
}

// 6. 检查使用次数
$user = $userList[$userIndex];
if (!isset($user['usageCount']) || !isset($user['maxUsage'])) {
    echo json_encode(['code'=>500, 'msg'=>'data.js缺少usageCount/maxUsage字段']);
    exit;
}

if ($user['usageCount'] >= $user['maxUsage']) {
    echo json_encode(['code'=>403, 'msg'=>'已达最大使用次数，禁止登录！']);
    exit;
}

// 7. 更新次数并写回 data.js
$userList[$userIndex]['usageCount']++;
$usageCount = $userList[$userIndex]['usageCount'];
$maxUsage = $user['maxUsage'];
$remaining = $maxUsage - $usageCount;

// 格式化写入（保留原有格式风格）
$newJsContent = "// 测试数据\nconst testData = " . json_encode($userList, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . ";\n";
if (!file_put_contents($dataFile, $newJsContent)) {
    echo json_encode(['code'=>500, 'msg'=>'data.js无写入权限']);
    exit;
}

// 8. 返回成功结果
echo json_encode([
    'code'=>200,
    'msg'=>'登录成功',
    'usageCount'=>$usageCount,
    'maxUsage'=>$maxUsage,
    'remaining'=>$remaining
]);
?>
