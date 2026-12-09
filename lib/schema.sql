CREATE TABLE IF NOT EXISTS config(
  k TEXT PRIMARY KEY,
  v TEXT
);

CREATE TABLE IF NOT EXISTS users(
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  username TEXT UNIQUE NOT NULL,
  pass TEXT NOT NULL,
  real_name TEXT,
  role TEXT NOT NULL DEFAULT 'staff',
  active INTEGER DEFAULT 1,
  created_at TEXT
);

CREATE TABLE IF NOT EXISTS projects(
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  code TEXT UNIQUE NOT NULL,
  name TEXT NOT NULL,
  customer TEXT,
  location TEXT,
  pm TEXT,
  tag TEXT NOT NULL DEFAULT 'intent',
  contract_amount REAL DEFAULT 0,
  start_date TEXT,
  end_date TEXT,
  note TEXT,
  created_at TEXT
);

CREATE TABLE IF NOT EXISTS contracts(
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  no TEXT,
  sign_date TEXT,
  amount REAL DEFAULT 0,
  tax_rate REAL DEFAULT 9,
  kind TEXT DEFAULT 'main',
  note TEXT
);

CREATE TABLE IF NOT EXISTS contract_changes(
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  no TEXT,
  kind TEXT DEFAULT 'add',
  amount REAL DEFAULT 0,
  sign_date TEXT,
  reason TEXT,
  created_at TEXT
);

CREATE TABLE IF NOT EXISTS target_costs(
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  subject TEXT NOT NULL,
  amount REAL DEFAULT 0,
  note TEXT
);
CREATE UNIQUE INDEX IF NOT EXISTS ux_target ON target_costs(project_id, subject);

CREATE TABLE IF NOT EXISTS progress_reports(
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  doc_no TEXT,
  period TEXT,
  report_date TEXT,
  output_value REAL DEFAULT 0,
  image_pct REAL DEFAULT 0,
  note TEXT
);

CREATE TABLE IF NOT EXISTS invoices(
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  no TEXT,
  issue_date TEXT,
  amount REAL DEFAULT 0,
  tax_rate REAL DEFAULT 9,
  note TEXT
);

CREATE TABLE IF NOT EXISTS receipts(
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  invoice_id INTEGER,
  receive_date TEXT,
  amount REAL DEFAULT 0,
  method TEXT,
  note TEXT
);

CREATE TABLE IF NOT EXISTS retentions(
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  base REAL DEFAULT 0,
  rate REAL DEFAULT 5,
  amount REAL DEFAULT 0,
  due_date TEXT,
  released_amount REAL DEFAULT 0,
  released_date TEXT,
  note TEXT
);

CREATE TABLE IF NOT EXISTS expenses(
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  subject TEXT NOT NULL,
  amount REAL DEFAULT 0,
  happen_date TEXT,
  payee TEXT,
  note TEXT,
  doc_no TEXT
);

CREATE TABLE IF NOT EXISTS warehouses(
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  code TEXT UNIQUE NOT NULL,
  name TEXT NOT NULL,
  kind TEXT NOT NULL DEFAULT 'hq',
  project_id INTEGER REFERENCES projects(id) ON DELETE CASCADE,
  keeper TEXT,
  active INTEGER DEFAULT 1
);

CREATE TABLE IF NOT EXISTS materials(
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  code TEXT UNIQUE NOT NULL,
  name TEXT NOT NULL,
  spec TEXT,
  unit TEXT DEFAULT '个',
  category TEXT,
  safety_qty REAL DEFAULT 0,
  note TEXT
);

CREATE TABLE IF NOT EXISTS suppliers(
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  name TEXT UNIQUE NOT NULL,
  contact TEXT,
  phone TEXT,
  note TEXT
);

CREATE TABLE IF NOT EXISTS prices(
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  material_id INTEGER NOT NULL REFERENCES materials(id) ON DELETE CASCADE,
  supplier_id INTEGER,
  price REAL DEFAULT 0,
  price_date TEXT,
  source TEXT DEFAULT 'order'
);

CREATE TABLE IF NOT EXISTS purchase_requests(
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  no TEXT,
  project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  apply_date TEXT,
  applicant TEXT,
  need_date TEXT,
  status TEXT DEFAULT 'pending_cost',
  note TEXT,
  cost_approver TEXT,
  cost_at TEXT,
  cost_note TEXT,
  mgr_approver TEXT,
  mgr_at TEXT,
  mgr_note TEXT
);

CREATE TABLE IF NOT EXISTS pr_approvals(
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  pr_id INTEGER NOT NULL REFERENCES purchase_requests(id) ON DELETE CASCADE,
  step TEXT NOT NULL,
  decision TEXT NOT NULL,
  approver TEXT,
  role TEXT,
  note TEXT,
  created_at TEXT
);

CREATE TABLE IF NOT EXISTS pr_lines(
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  pr_id INTEGER NOT NULL REFERENCES purchase_requests(id) ON DELETE CASCADE,
  material_id INTEGER NOT NULL,
  qty REAL DEFAULT 0,
  note TEXT
);

CREATE TABLE IF NOT EXISTS purchase_orders(
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  no TEXT,
  pr_id INTEGER,
  project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  supplier_id INTEGER,
  order_date TEXT,
  status TEXT DEFAULT 'open',
  note TEXT
);

CREATE TABLE IF NOT EXISTS po_lines(
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  po_id INTEGER NOT NULL REFERENCES purchase_orders(id) ON DELETE CASCADE,
  material_id INTEGER NOT NULL,
  qty REAL DEFAULT 0,
  price REAL DEFAULT 0,
  tax_rate REAL DEFAULT 13
);

CREATE TABLE IF NOT EXISTS stock_docs(
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  no TEXT UNIQUE NOT NULL,
  type TEXT NOT NULL,
  doc_date TEXT,
  project_id INTEGER REFERENCES projects(id) ON DELETE SET NULL,
  from_wh INTEGER,
  to_wh INTEGER,
  supplier_id INTEGER,
  po_id INTEGER,
  operator TEXT,
  status TEXT DEFAULT 'draft',
  note TEXT,
  created_at TEXT,
  posted_by TEXT,
  posted_at TEXT
);

CREATE TABLE IF NOT EXISTS stock_lines(
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  doc_id INTEGER NOT NULL REFERENCES stock_docs(id) ON DELETE CASCADE,
  material_id INTEGER NOT NULL,
  qty REAL DEFAULT 0,
  price REAL DEFAULT 0,
  amount REAL DEFAULT 0,
  note TEXT
);

CREATE TABLE IF NOT EXISTS stock(
  wh_id INTEGER NOT NULL,
  material_id INTEGER NOT NULL,
  qty REAL DEFAULT 0,
  amount REAL DEFAULT 0,
  PRIMARY KEY (wh_id, material_id)
);

CREATE TABLE IF NOT EXISTS project_logs(
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  action TEXT,
  detail TEXT,
  user TEXT,
  created_at TEXT
);

-- 项目成本明细：按区域/楼栋登记材料与施工（劳务）两套单价，意向订单可存多个版本
CREATE TABLE IF NOT EXISTS cost_versions(
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  ver INTEGER NOT NULL,
  title TEXT,
  note TEXT,
  created_by TEXT,
  created_at TEXT,
  is_current INTEGER DEFAULT 0
);

CREATE TABLE IF NOT EXISTS cost_items(
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
  version_id INTEGER NOT NULL REFERENCES cost_versions(id) ON DELETE CASCADE,
  area TEXT,
  name TEXT,
  spec TEXT DEFAULT '',
  unit TEXT,
  qty REAL DEFAULT 0,
  labor_price REAL DEFAULT 0,
  material_price REAL DEFAULT 0,
  source TEXT DEFAULT '',
  labor_source TEXT DEFAULT '',
  note TEXT,
  sort INTEGER DEFAULT 0
);
