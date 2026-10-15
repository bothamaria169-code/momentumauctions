<?php
// ============================================================
// admin_email_centre.php — WYSIWYG Email Centre (admin only)
// ============================================================
session_start();
require 'config.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'admin') {
    header('Location: login.php');
    exit;
}

// Registered users (exclude bots)
$users = [];
try {
    $users = $pdo->query("
        SELECT id, full_name, email, is_verified, status
        FROM users
        WHERE role <> 'bot' AND email IS NOT NULL AND email <> ''
        ORDER BY full_name ASC
    ")->fetchAll();
} catch (Throwable $e) { $users = []; }

// Pre-select a segment when linked from the dashboard (?segment=inactive)
$preSegment = $_GET['segment'] ?? '';
if (!in_array($preSegment, ['inactive', 'active', 'verified', 'all'], true)) {
    $preSegment = '';
}

$inactiveCount = 0;
$activeCount   = 0;
foreach ($users as $u) {
    if ($u['status'] === 'inactive') $inactiveCount++;
    if ($u['status'] === 'active')   $activeCount++;
}

// Seeded + custom templates
$templates = [];
try {
    $templates = $pdo->query("SELECT template_key, name, subject, body_html FROM email_templates ORDER BY id ASC")->fetchAll();
} catch (Throwable $e) { $templates = []; }

// Recent send log
$log = [];
try {
    $log = $pdo->query("SELECT recipient_email, subject, status, sent_at FROM email_log ORDER BY id DESC LIMIT 15")->fetchAll();
} catch (Throwable $e) { $log = []; }

$verifiedCount = 0;
foreach ($users as $u) { if (!empty($u['is_verified'])) $verifiedCount++; }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Email Centre - Momentum Auctions</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="icon" href="logo.png" type="image/png">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body>
    <?php include 'live_ticker.php'; ?>
    <?php include __DIR__ . '/nav.php'; ?>

    <div class="container">
        <h1 class="page-title"><i class="fas fa-paper-plane" style="color:#c8102e;"></i> Email Centre</h1>
        <p class="sub">Build an email with the visual editor, load a template, pick your recipients, preview, then send.</p>

        <div id="alertBox" class="alert"></div>

        <div class="compose-grid">
            <!-- ===== COMPOSE ===== -->
            <div>
                <div class="card">
                    <h2><i class="fas fa-pen-nib" style="color:#c8102e;"></i> Compose</h2>

                    <label for="templateSelect">Start from a template</label>
                    <select id="templateSelect">
                        <option value="">— Blank —</option>
                        <?php foreach ($templates as $t): ?>
                            <option value="<?= htmlspecialchars($t['template_key']) ?>"><?= htmlspecialchars($t['name']) ?></option>
                        <?php endforeach; ?>
                    </select>

                    <div class="field-row">
                        <div>
                            <label for="vehicleField">Vehicle (fills <code>{{vehicle}}</code>)</label>
                            <input type="text" id="vehicleField" placeholder="e.g. 2018 Toyota Hilux 2.4GD-6">
                        </div>
                        <div>
                            <label for="amountField">Amount (fills <code>{{amount}}</code>)</label>
                            <input type="text" id="amountField" placeholder="e.g. 86,460.00">
                        </div>
                    </div>

                    <label for="subjectField">Subject</label>
                    <input type="text" id="subjectField" placeholder="Email subject line">

                    <label>Message body</label>
                    <div class="wysiwyg-toolbar" id="toolbar">
                        <button type="button" data-cmd="bold" title="Bold"><i class="fas fa-bold"></i></button>
                        <button type="button" data-cmd="italic" title="Italic"><i class="fas fa-italic"></i></button>
                        <button type="button" data-cmd="underline" title="Underline"><i class="fas fa-underline"></i></button>
                        <span class="sep"></span>
                        <select data-cmd="formatBlock" title="Text style">
                            <option value="p">Paragraph</option>
                            <option value="h1">Heading 1</option>
                            <option value="h2">Heading 2</option>
                            <option value="h3">Heading 3</option>
                        </select>
                        <span class="sep"></span>
                        <button type="button" data-cmd="insertUnorderedList" title="Bullet list"><i class="fas fa-list-ul"></i></button>
                        <button type="button" data-cmd="insertOrderedList" title="Numbered list"><i class="fas fa-list-ol"></i></button>
                        <span class="sep"></span>
                        <button type="button" data-cmd="justifyLeft" title="Align left"><i class="fas fa-align-left"></i></button>
                        <button type="button" data-cmd="justifyCenter" title="Align center"><i class="fas fa-align-center"></i></button>
                        <button type="button" data-cmd="justifyRight" title="Align right"><i class="fas fa-align-right"></i></button>
                        <span class="sep"></span>
                        <button type="button" data-cmd="createLink" title="Insert link"><i class="fas fa-link"></i></button>
                        <button type="button" data-cmd="insertImage" title="Insert image (URL)"><i class="fas fa-image"></i></button>
                        <input type="color" data-cmd="foreColor" title="Text colour" value="#c8102e">
                        <span class="sep"></span>
                        <button type="button" data-cmd="removeFormat" title="Clear formatting"><i class="fas fa-eraser"></i></button>
                    </div>
                    <div id="editor" contenteditable="true"></div>

                    <div class="placeholders" id="placeholders">
                        <span style="font-size:12px;color:#999;align-self:center;">Insert:</span>
                        <button type="button" data-ph="{{name}}">{{name}}</button>
                        <button type="button" data-ph="{{vehicle}}">{{vehicle}}</button>
                        <button type="button" data-ph="{{amount}}">{{amount}}</button>
                        <button type="button" data-ph="{{reference}}">{{reference}}</button>
                        <button type="button" data-ph="{{email}}">{{email}}</button>
                        <button type="button" data-ph="{{regfee}}">{{regfee}}</button>
                    </div>
                    <p class="hint">Placeholders are automatically filled per recipient when sending (e.g. <code>{{name}}</code> → each person's name, <code>{{reference}}</code> → MOM-&lt;id&gt;).</p>
                </div>

                <!-- ===== PREVIEW ===== -->
                <div class="card">
                    <div class="tabs2">
                        <button class="active" type="button" id="tabPreview"><i class="fas fa-eye"></i> Live Preview</button>
                        <button type="button" id="tabHtml"><i class="fas fa-code"></i> HTML Source</button>
                    </div>
                    <iframe id="previewFrame" title="Email preview"></iframe>
                    <textarea id="htmlSource" style="display:none; height:460px; font-family:monospace; font-size:12px;" readonly></textarea>
                    <p class="hint">Preview shows the email with the first recipient's sample data.</p>
                </div>
            </div>

            <!-- ===== RECIPIENTS ===== -->
            <div>
                <div class="card">
                    <h2><i class="fas fa-users" style="color:#c8102e;"></i> Recipients <span class="count-pill" id="rcpCount" style="margin-left:auto;">0</span></h2>

                    <div class="rcp-quick">
                        <button type="button" onclick="selectRcp('all')">All (<?= count($users) ?>)</button>
                        <button type="button" onclick="selectRcp('active')">Active (<?= $activeCount ?>)</button>
                        <button type="button" class="quick-inactive" onclick="selectRcp('inactive')">Inactive list (<?= $inactiveCount ?>)</button>
                        <button type="button" onclick="selectRcp('verified')">Verified (<?= $verifiedCount ?>)</button>
                        <button type="button" onclick="selectRcp('none')">Clear</button>
                    </div>
                    <p class="hint" style="margin:-4px 0 10px;">
                        <strong>Inactive list</strong> = registered accounts that haven't paid the <?= regFeeLabel(0) ?> auction registration — the group to send "register to bid" newsletters to.
                    </p>

                    <input type="text" id="userSearch" placeholder="Search name or email..." style="margin-bottom:10px;">

                    <div class="user-list" id="userList">
                        <?php if (empty($users)): ?>
                            <div style="padding:16px;color:#999;text-align:center;">No users found.</div>
                        <?php else: foreach ($users as $u): ?>
                            <label class="user-row" data-name="<?= htmlspecialchars(strtolower($u['full_name'] . ' ' . $u['email'])) ?>"
                                   data-verified="<?= !empty($u['is_verified']) ? '1' : '0' ?>"
                                   data-status="<?= htmlspecialchars($u['status']) ?>">
                                <input type="checkbox" class="user-check" value="<?= (int)$u['id'] ?>">
                                <span>
                                    <span class="u-name"><?= htmlspecialchars($u['full_name']) ?></span><br>
                                    <span class="u-email"><?= htmlspecialchars($u['email']) ?></span>
                                </span>
                                <?php if ($u['status'] === 'inactive'): ?>
                                    <span class="badge-inactive">Inactive</span>
                                <?php elseif ($u['status'] === 'suspended'): ?>
                                    <span class="badge-unverified">Suspended</span>
                                <?php elseif (!empty($u['is_verified'])): ?>
                                    <span class="badge-verified">Verified</span>
                                <?php else: ?>
                                    <span class="badge-unverified">Unverified</span>
                                <?php endif; ?>
                            </label>
                        <?php endforeach; endif; ?>
                    </div>

                    <label for="manualEmails">Additional email addresses</label>
                    <textarea id="manualEmails" rows="3" placeholder="one@example.com, two@example.com"></textarea>
                    <p class="hint">Comma, space or newline separated. Useful for non-registered recipients.</p>
                </div>
            </div>
        </div>

        <!-- ===== SEND BAR ===== -->
        <div class="send-bar">
            <button class="btn" id="sendBtn"><i class="fas fa-paper-plane"></i> Send Email</button>
            <button class="btn btn-secondary" id="refreshPreview"><i class="fas fa-sync"></i> Refresh Preview</button>
            <span id="sendStatus" style="color:#777;font-size:14px;"></span>
        </div>

        <!-- ===== RECENT SENDS ===== -->
        <div class="card" style="margin-top:20px;">
            <h2><i class="fas fa-clock-rotate-left" style="color:#c8102e;"></i> Recent Sends</h2>
            <?php if (empty($log)): ?>
                <p style="color:#999;">No emails sent yet.</p>
            <?php else: ?>
                <table class="log">
                    <thead><tr><th>Recipient</th><th>Subject</th><th>Status</th><th>When</th></tr></thead>
                    <tbody>
                        <?php foreach ($log as $l): ?>
                            <tr>
                                <td><?= htmlspecialchars($l['recipient_email']) ?></td>
                                <td><?= htmlspecialchars($l['subject']) ?></td>
                                <td class="st-<?= $l['status'] === 'sent' ? 'sent' : 'failed' ?>"><?= ucfirst($l['status']) ?></td>
                                <td><?= date('d M Y H:i', strtotime($l['sent_at'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>

    <script>
        const EMAIL_TEMPLATES = <?= json_encode($templates, JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

        const editor = document.getElementById('editor');
        const subjectField = document.getElementById('subjectField');
        const vehicleField = document.getElementById('vehicleField');
        const amountField = document.getElementById('amountField');
        const previewFrame = document.getElementById('previewFrame');
        const htmlSource = document.getElementById('htmlSource');

        // ---- WYSIWYG toolbar ----
        document.getElementById('toolbar').addEventListener('click', (e) => {
            const btn = e.target.closest('button[data-cmd]');
            if (!btn) return;
            const cmd = btn.dataset.cmd;
            editor.focus();
            if (cmd === 'createLink') {
                const url = prompt('Enter the link URL:', 'https://');
                if (url) document.execCommand('createLink', false, url);
            } else if (cmd === 'insertImage') {
                const url = prompt('Enter the image URL:', 'https://');
                if (url) document.execCommand('insertImage', false, url);
            } else {
                document.execCommand(cmd, false, null);
            }
            updatePreview();
        });
        document.querySelector('#toolbar select[data-cmd="formatBlock"]').addEventListener('change', function() {
            editor.focus();
            document.execCommand('formatBlock', false, this.value);
            this.selectedIndex = 0;
            updatePreview();
        });
        document.querySelector('#toolbar input[data-cmd="foreColor"]').addEventListener('input', function() {
            editor.focus();
            document.execCommand('foreColor', false, this.value);
            updatePreview();
        });

        // ---- Placeholder insert ----
        document.getElementById('placeholders').addEventListener('click', (e) => {
            const b = e.target.closest('button[data-ph]');
            if (!b) return;
            editor.focus();
            document.execCommand('insertText', false, b.dataset.ph);
            updatePreview();
        });

        // ---- Template loader ----
        document.getElementById('templateSelect').addEventListener('change', function() {
            const key = this.value;
            if (!key) { editor.innerHTML = '<p></p>'; subjectField.value = ''; updatePreview(); return; }
            const tpl = EMAIL_TEMPLATES.find(t => t.template_key === key);
            if (tpl) {
                subjectField.value = tpl.subject;
                editor.innerHTML = tpl.body_html;
                updatePreview();
            }
        });

        // ---- Sample data for preview ----
        function sampleData() {
            const firstChecked = document.querySelector('.user-check:checked');
            let name = 'John Sample', email = 'john@example.com', ref = 'MOM-1';
            if (firstChecked) {
                const row = firstChecked.closest('.user-row');
                name = row.querySelector('.u-name').textContent.trim();
                email = row.querySelector('.u-email').textContent.trim();
                ref = 'MOM-' + firstChecked.value;
            }
            return {
                '{{name}}': name,
                '{{email}}': email,
                '{{vehicle}}': vehicleField.value || '[vehicle]',
                '{{amount}}': amountField.value || '[amount]',
                '{{reference}}': ref,
                '{{regfee}}': <?= json_encode(regFeeLabel()) ?>
            };
        }
        function fillPlaceholders(str) {
            const d = sampleData();
            return str.replace(/\{\{name\}\}|\{\{email\}\}|\{\{vehicle\}\}|\{\{amount\}\}|\{\{reference\}\}|\{\{regfee\}\}/g, m => d[m]);
        }

        // ---- Preview ----
        function updatePreview() {
            const html = fillPlaceholders(editor.innerHTML);
            const doc = previewFrame.contentDocument || previewFrame.contentWindow.document;
            doc.open();
            doc.write('<!DOCTYPE html><html><head><meta charset="UTF-8"><style>body{margin:0;padding:16px;font-family:Segoe UI,Arial,sans-serif;background:#f0f0f0;}</style></head><body>' + html + '</body></html>');
            doc.close();
            htmlSource.value = editor.innerHTML;
        }
        editor.addEventListener('input', updatePreview);
        vehicleField.addEventListener('input', updatePreview);
        amountField.addEventListener('input', updatePreview);
        document.getElementById('refreshPreview').addEventListener('click', updatePreview);

        // Preview / HTML tabs
        document.getElementById('tabPreview').addEventListener('click', function() {
            this.classList.add('active'); document.getElementById('tabHtml').classList.remove('active');
            previewFrame.style.display = 'block'; htmlSource.style.display = 'none';
        });
        document.getElementById('tabHtml').addEventListener('click', function() {
            this.classList.add('active'); document.getElementById('tabPreview').classList.remove('active');
            previewFrame.style.display = 'none'; htmlSource.style.display = 'block'; htmlSource.value = editor.innerHTML;
        });

        // ---- Recipients ----
        const userChecks = () => Array.from(document.querySelectorAll('.user-check'));
        function updateRcpCount() {
            const n = userChecks().filter(c => c.checked).length;
            document.getElementById('rcpCount').textContent = n;
        }
        function selectRcp(mode) {
            userChecks().forEach(c => {
                const row = c.closest('.user-row');
                if (mode === 'all') c.checked = true;
                else if (mode === 'none') c.checked = false;
                else if (mode === 'verified') c.checked = row.dataset.verified === '1';
                else if (mode === 'inactive') c.checked = row.dataset.status === 'inactive';
                else if (mode === 'active') c.checked = row.dataset.status === 'active';
            });
            updateRcpCount(); updatePreview();
        }
        document.getElementById('userList').addEventListener('change', () => { updateRcpCount(); updatePreview(); });
        document.getElementById('userSearch').addEventListener('input', function() {
            const q = this.value.trim().toLowerCase();
            document.querySelectorAll('.user-row').forEach(r => {
                r.style.display = r.dataset.name.includes(q) ? 'flex' : 'none';
            });
        });

        // ---- Alerts ----
        function showAlert(type, msg) {
            const a = document.getElementById('alertBox');
            a.className = 'alert alert-' + type + ' show';
            a.textContent = msg;
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }

        // ---- Send ----
        document.getElementById('sendBtn').addEventListener('click', async function() {
            const subject = subjectField.value.trim();
            const body = editor.innerHTML;
            const ids = userChecks().filter(c => c.checked).map(c => c.value);
            const manual = document.getElementById('manualEmails').value.trim();

            if (!subject) { showAlert('error', 'Please enter a subject.'); return; }
            if (!editor.textContent.trim()) { showAlert('error', 'The message body is empty.'); return; }
            if (!ids.length && !manual) { showAlert('error', 'Please select at least one recipient.'); return; }

            const total = ids.length + (manual ? manual.split(/[\s,;]+/).filter(Boolean).length : 0);
            if (!confirm('Send this email to approximately ' + total + ' recipient(s)?')) return;

            const fd = new FormData();
            fd.append('action', 'send_bulk');
            fd.append('subject', subject);
            fd.append('body', body);
            fd.append('vehicle', vehicleField.value.trim());
            fd.append('amount', amountField.value.trim());
            fd.append('template_key', document.getElementById('templateSelect').value);
            ids.forEach(id => fd.append('user_ids[]', id));
            fd.append('manual_emails', manual);

            this.disabled = true;
            document.getElementById('sendStatus').textContent = 'Sending...';
            try {
                const res = await fetch('process_email.php', { method: 'POST', body: fd });
                const result = await res.json();
                if (result.success) {
                    showAlert('success', result.message);
                    document.getElementById('sendStatus').textContent = 'Done.';
                    setTimeout(() => location.reload(), 2500);
                } else {
                    showAlert('error', result.message);
                    document.getElementById('sendStatus').textContent = '';
                }
            } catch (e) {
                showAlert('error', 'A network error occurred. Please try again.');
                document.getElementById('sendStatus').textContent = '';
            }
            this.disabled = false;
        });

        // Init
        if (!editor.innerHTML.trim()) editor.innerHTML = '<p></p>';

        // Arriving from "Email the Inactive list" — preselect that segment
        // and load the register-to-bid newsletter.
        const PRE_SEGMENT = <?= json_encode($preSegment) ?>;
        if (PRE_SEGMENT) {
            selectRcp(PRE_SEGMENT);
            if (PRE_SEGMENT === 'inactive') {
                const sel = document.getElementById('templateSelect');
                if (sel && EMAIL_TEMPLATES.some(t => t.template_key === 'register_reminder')) {
                    sel.value = 'register_reminder';
                    sel.dispatchEvent(new Event('change'));
                }
            }
        }

        updatePreview();
        updateRcpCount();
    </script>
</body>
</html>
