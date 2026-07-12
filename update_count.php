<?php
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=utf-8");
error_reporting(0);

// 1. 接收参数
$name = trim($_REQUEST['name'] ?? '');
$idCard = trim($_REQUEST['idCard'] ?? '');
if (empty($name) || empty($idCard)) {
    echo json_encode(['code'=>400, 'msg'=>'姓名和身份证号不能为空']);
    exit;
}

// 2. 读取 data.js 原始内容
$dataFile = __DIR__ . '/data.js';
if (!file_exists($dataFile)) {
    echo json_encode(['code'=>404, 'msg'=>'data.js文件不存在']);
    exit;
}
$jsContent = file_get_contents($dataFile);
$originalContent = $jsContent; // 保存原始内容用于恢复格式

// 3. 字符串匹配找用户（核心：不解析JSON，直接匹配）
$namePattern = preg_quote($name, '/');
$idCardPattern = preg_quote($idCard, '/');
// 匹配格式：{ name: 'abc', idCard: '370123...', usageCount: 0, maxUsage: 5 }
$pattern = '/\{[^\}]*name:\s*[\'"]' . $namePattern . '[\'"],[^\}]*idCard:\s*[\'"]' . $idCardPattern . '[\'"],[^\}]*usageCount:\s*(\d+),[^\}]*maxUsage:\s*(\d+)[^\}]*\}/i';

if (!preg_match($pattern, $jsContent, $matches)) {
    echo json_encode(['code'=>404, 'msg'=>'姓名或身份证号错误，请检查后重试！']);
    exit;
}

// 4. 提取次数信息
$usageCount = intval($matches[1]);
$maxUsage = intval($matches[2]);

// 5. 检查次数是否超限
if ($usageCount >= $maxUsage) {
    echo json_encode(['code'=>403, 'msg'=>'已达最大使用次数（'.$maxUsage.'次），禁止登录！']);
    exit;
}

// 6. 替换 usageCount 数值（核心：直接改字符串）
$newUsageCount = $usageCount + 1;
$jsContent = preg_replace(
    '/(name:\s*[\'"]' . $namePattern . '[\'"],[^\}]*idCard:\s*[\'"]' . $idCardPattern . '[\'"],[^\}]*usageCount:\s*)\d+/i',
    '${1}' . $newUsageCount,
    $jsContent
);

// 7. 写回文件（保留原有格式）
if (!file_put_contents($dataFile, $jsContent)) {
    echo json_encode(['code'=>500, 'msg'=>'data.js无写入权限，请执行：chmod 775 /var/www/html/data.js']);
    exit;
}

// 8. 返回成功结果
$remaining = $maxUsage - $newUsageCount;
echo json_encode([
    'code'=>200,
    'msg'=>'登录成功！已使用'.$newUsageCount.'次，剩余'.$remaining.'次',
    'usageCount'=>$newUsageCount,
    'maxUsage'=>$maxUsage,
    'remaining'=>$remaining
]);
