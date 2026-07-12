<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
$pages = ['mode' => 'exam-mode.html', 'theory' => 'exam.html', 'practical' => 'practical-exam.html'];
$page = (string)($_GET['page'] ?? ''); $token = (string)($_GET['session'] ?? '');
if (!isset($pages[$page]) || !session_user($token)) { header('Location: login.html', true, 302); exit; }
header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store'); header('X-Frame-Options: DENY'); readfile(__DIR__ . '/' . $pages[$page]);
