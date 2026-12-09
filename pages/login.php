<?php
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $name = (string)post('username', '');
    $pass = (string)post('password', '');
    $row  = one("SELECT * FROM users WHERE username=? AND active=1", [$name]);
    if ($row && password_verify($pass, $row['pass'])) {
        session_regenerate_id(true);
        $_SESSION['uid']  = (int)$row['id'];
        $_SESSION['role'] = $row['role'];
        $_SESSION['name'] = $row['real_name'];
        redirect('index.php?r=dashboard');
    }
    flash('用户名或密码不正确', 'err');
}

$company = cfg('company', '示例弱电工程有限公司');
?>
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<title>登录 · <?= e($company) ?></title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="assets/app.css">
</head>
<body class="login-body">
<div class="login-wrap">
  <div class="login-side">
    <div class="login-brand">弱电工程 · 库存管理</div>
    <div class="login-title">一个项目号，<br>穿透合同、采购、出入库与回款。</div>
    <ul class="login-points">
      <li>项目主档带四段标签，看清在手订单结构</li>
      <li>本级库与项目库两级，调拨退料必经本级库</li>
      <li>出入库自动归集材料成本，单据一键打印</li>
    </ul>
    <div class="login-foot"><?= e($company) ?></div>
  </div>
  <form class="login-card" method="post" action="index.php?r=login">
    <?= csrf_field() ?>
    <h2>登录系统</h2>
    <p class="muted">请使用公司分配的账号</p>
    <?= flash_out() ?>
    <label>账号
      <input type="text" name="username" autocomplete="username" autofocus required value="admin">
    </label>
    <label>密码
      <input type="password" name="password" autocomplete="current-password" required value="">
    </label>
    <button class="btn primary block" type="submit">进入系统</button>
    <div class="login-hint">首次使用：<b>admin / admin123</b>，登录后请立即修改密码</div>
  </form>
</div>
</body>
</html>
