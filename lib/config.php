<?php
// 基础配置
define('APP_NAME', '弱电工程与库存管理系统');
define('BASE_DIR', dirname(__DIR__));
define('DATA_DIR', BASE_DIR . '/data');
define('APP_VER', '1.0');

if (!is_dir(DATA_DIR)) { @mkdir(DATA_DIR, 0777, true); }

date_default_timezone_set('Asia/Shanghai');

// 业务枚举（与流程图口径一致）
const PROJECT_TAGS = [
    'intent'  => ['意向订单', 'gray'],
    'pending' => ['待进场订单', 'amber'],
    'onsite'  => ['已进场订单', 'green'],
    'done'    => ['完工订单', 'slate'],
];

const COST_SUBJECTS = ['材料费', '劳务与分包费', '机械与机具费', '其他直接费', '项目管理费'];

const WAREHOUSE_KINDS = [
    'hq'      => '公司本级库',
    'project' => '项目库',
    'temp'    => '周转仓',
];
