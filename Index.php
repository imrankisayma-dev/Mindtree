<?php
declare(strict_types=1);
session_start();

/*
 * WEBSITE CREATOR - Single file PHP application
 * Requirements: PHP 8.0+ with fileinfo and writable hosting directory.
 * Optional AI: set environment variable OPENAI_API_KEY.
 * Admin password: set WC_ADMIN_PASSWORD on your hosting.
 */

date_default_timezone_set('Asia/Kolkata');

$brand = 'WEBSITE CREATOR';
$ordersDir = __DIR__ . '/wc_private_orders';
$uploadDir = $ordersDir . '/uploads';
if (!is_dir($ordersDir)) { @mkdir($ordersDir, 0750, true); }
if (!is_dir($uploadDir)) { @mkdir($uploadDir, 0750, true); }

// Block direct web access to saved orders/uploads on Apache.
$htaccess = $ordersDir . '/.htaccess';
if (!file_exists($htaccess)) {
    @file_put_contents($htaccess, "Require all denied\nDeny from all\n");
}
$indexGuard = $ordersDir . '/index.php';
if (!file_exists($indexGuard)) { @file_put_contents($indexGuard, "<?php http_response_code(404); exit;"); }

function e(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function load_orders(string $dir): array {
    $file = $dir . '/orders.json';
    if (!is_file($file)) return [];
    $data = json_decode((string)file_get_contents($file), true);
    return is_array($data) ? $data : [];
}
function save_orders(string $dir, array $orders): bool {
    return file_put_contents($dir . '/orders.json', json_encode($orders, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX) !== false;
}
function is_offer_day(): bool {
    // Eid dates are managed by admin; Friday is automatic.
    return (int)date('N') === 5;
}
function current_price(): int { return is_offer_day() ? 1000 : 2000; }
function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(24));
    return $_SESSION['csrf'];
}
function valid_csrf(): bool {
    return isset($_POST['csrf'], $_SESSION['csrf']) && hash_equals($_SESSION['csrf'], (string)$_POST['csrf']);
}
function json_response(array $data, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}
function ask_ai(string $question): string {
    $apiKey = getenv('OPENAI_API_KEY') ?: '';
    if ($apiKey === '') {
        return "Aap pareshan na hon. Aap apni website ka naam, business ki qisam, zaroori pages, photos aur contact details likh dein. Misal: 'Mujhe hospital ki website chahiye jisme Home, About, Services, Doctors aur Contact pages hon.' Aapka sawal order ke saath admin ko bhi bhej sakte hain. Live AI jawab ke liye hosting par OPENAI_API_KEY connect karna zaroori hai.";
    }
    $payload = [
        'model' => 'gpt-4.1-mini',
        'input' => [
            ['role' => 'system', 'content' => 'You are a helpful website-planning assistant. Reply in simple Roman Urdu. Explain clearly, ask one useful follow-up question when needed. Do not claim that a website has been published.'],
            ['role' => 'user', 'content' => $question]
        ]
    ];
    $ch = curl_init('https://api.openai.com/v1/responses');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $apiKey],
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_TIMEOUT => 35
    ]);
    $response = curl_exec($ch);
    $error = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($response === false || $status < 200 || $status >= 300) {
        return 'Maazrat, AI se abhi rabta nahi ho saka. Apna sawal order form mein likh dein; admin aapki madad karega.';
    }
    $decoded = json_decode($response, true);
    $text = '';
    foreach (($decoded['output'] ?? []) as $item) {
        foreach (($item['content'] ?? []) as $content) {
            if (($content['type'] ?? '') === 'output_text') $text .= ($content['text'] ?? '');
        }
    }
    return $text !== '' ? $text : 'Aap apni website ka idea thori tafseel se likhein.';
}

$action = $_POST['action'] ?? $_GET['action'] ?? '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !valid_csrf()) {
    if (in_array($action, ['ask_ai'], true)) json_response(['ok'=>false, 'reply'=>'Page refresh karke dobara koshish karein.'], 419);
    http_response_code(419); exit('Session expire ho gaya. Page refresh karein.');
}

if ($action === 'ask_ai' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $question = trim((string)($_POST['question'] ?? ''));
    if ($question === '') json_response(['ok'=>false, 'reply'=>'Pehle apna sawal likhein.'], 422);
    if (mb_strlen($question) > 2500) json_response(['ok'=>false, 'reply'=>'Sawal 2500 characters se chhota rakhein.'], 422);
    json_response(['ok'=>true, 'reply'=>ask_ai($question)]);
}

if ($action === 'submit_order' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = trim((string)($_POST['name'] ?? ''));
    $phone = trim((string)($_POST['phone'] ?? ''));
    $prompt = trim((string)($_POST['prompt'] ?? ''));
    if ($name === '' || $phone === '' || $prompt === '') {
        header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?') . '?sent=missing#order');
        exit;
    }
    if (mb_strlen($prompt) > 12000) {
        header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?') . '?sent=long#order');
        exit;
    }
    $orders = load_orders($ordersDir);
    $today = date('Y-m-d');
    $todayCount = count(array_filter($orders, fn($o) => ($o['date'] ?? '') === $today));
    if ($todayCount >= 1000) {
        header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?') . '?sent=limit#order');
        exit;
    }
    $offer = is_offer_day();
    $price = $offer ? 1000 : 2000;
    $id = 'WC-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
    $order = [
        'id'=>$id, 'date'=>$today, 'time'=>date('H:i:s'), 'name'=>$name,
        'phone'=>$phone, 'prompt'=>$prompt, 'price'=>$price,
        'offer'=>$offer ? 'Friday Special' : 'Regular Price',
        'status'=>'New', 'payment_status'=>'Pending', 'file'=>''
    ];
    if (isset($_FILES['attachment']) && $_FILES['attachment']['error'] === UPLOAD_ERR_OK) {
        $file = $_FILES['attachment'];
        if ($file['size'] <= 5 * 1024 * 1024) {
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime = $finfo->file($file['tmp_name']);
            $allowed = ['image/jpeg'=>'jpg', 'image/png'=>'png', 'image/webp'=>'webp', 'application/pdf'=>'pdf'];
            if (isset($allowed[$mime])) {
                $filename = $id . '.' . $allowed[$mime];
                if (move_uploaded_file($file['tmp_name'], $uploadDir . '/' . $filename)) $order['file'] = $filename;
            }
        }
    }
    array_unshift($orders, $order);
    if (!save_orders($ordersDir, $orders)) {
        header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?') . '?sent=error#order');
        exit;
    }
    $_SESSION['last_order_id'] = $id;
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?') . '?sent=ok#order');
    exit;
}

$adminPassword = getenv('WC_ADMIN_PASSWORD') ?: 'ChangeThisAdminPassword!';
if ($action === 'admin_login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $provided = (string)($_POST['password'] ?? '');
    if (hash_equals($adminPassword, $provided)) {
        $_SESSION['wc_admin'] = true;
        header('Location: ?admin=1'); exit;
    }
    header('Location: ?admin=1&login=failed'); exit;
}
if ($action === 'logout') { unset($_SESSION['wc_admin']); header('Location: ./'); exit; }
if ($action === 'update_order' && !empty($_SESSION['wc_admin']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $orders = load_orders($ordersDir);
    foreach ($orders as &$order) {
        if (($order['id'] ?? '') === (string)($_POST['order_id'] ?? '')) {
            $status = (string)($_POST['status'] ?? 'New');
            $pay = (string)($_POST['payment_status'] ?? 'Pending');
            if (in_array($status, ['New','In Progress','Completed','Cancelled'], true)) $order['status'] = $status;
            if (in_array($pay, ['Pending','Paid','Refunded'], true)) $order['payment_status'] = $pay;
        }
    }
    unset($order); save_orders($ordersDir, $orders);
    header('Location: ?admin=1#orders'); exit;
}

$isAdminPage = isset($_GET['admin']);
$orders = load_orders($ordersDir);
$todayCount = count(array_filter($orders, fn($o) => ($o['date'] ?? '') === date('Y-m-d')));
$price = current_price();
$offerActive = is_offer_day();
$eidDates = []; // Admin can add annual Eid dates here in YYYY-MM-DD format.
$eidActive = in_array(date('Y-m-d'), $eidDates, true);
if ($eidActive) { $offerActive = true; $price = 1000; }
$notice = (string)($_GET['sent'] ?? '');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($brand) ?> - Apni Website Banwayein</title>
<meta name="description" content="Apne business ke liye professional website banwayein.">
<style>
:root{--ink:#132238;--muted:#64748b;--green:#16a34a;--green2:#15803d;--bg:#f4f7fb;--line:#e5eaf1}
*{box-sizing:border-box}html{scroll-behavior:smooth}body{margin:0;background:var(--bg);font-family:Arial,Helvetica,sans-serif;color:var(--ink);line-height:1.55}
a{color:inherit}.wrap{max-width:1050px;margin:auto;padding:0 18px}.top{background:#101e32;color:#fff;padding:18px 0}.nav{display:flex;align-items:center;justify-content:space-between;gap:12px}.logo{font-weight:900;letter-spacing:.7px;font-size:20px}.pill{background:#dcfce7;color:#166534;border-radius:30px;padding:5px 11px;font-size:12px;font-weight:800}
.hero{background:linear-gradient(135deg,#10243d,#183b5c);color:#fff;padding:58px 0 48px;text-align:center}.hero h1{font-size:clamp(30px,5vw,48px);line-height:1.12;margin:0 0 14px}.hero p{color:#d6e2ee;max-width:650px;margin:0 auto 22px}.hero a{display:inline-block;background:#16a34a;color:#fff;text-decoration:none;padding:12px 23px;border-radius:10px;font-weight:800}
main{padding:30px 0 55px}.card{background:#fff;border:1px solid var(--line);border-radius:18px;padding:24px;margin:0 0 20px;box-shadow:0 8px 28px #152b4608}.card h2{margin:0 0 7px;font-size:23px}.sub{color:var(--muted);margin:0 0 18px}.field{margin:14px 0}.field label{display:block;font-weight:700;margin-bottom:7px}.field input,.field textarea,.field select{width:100%;padding:13px 14px;border:1px solid #d6deea;border-radius:10px;font:inherit;background:#fff}.field textarea{min-height:155px;resize:vertical}.btn{border:0;border-radius:10px;padding:13px 18px;background:var(--green);color:white;font-weight:800;font-size:15px;cursor:pointer;text-decoration:none;display:inline-block}.btn:hover{background:var(--green2)}.btn:disabled{opacity:.5;cursor:not-allowed}.btn.full{width:100%}.price-row{display:flex;align-items:center;justify-content:space-between;gap:15px;border-bottom:1px solid var(--line);padding:12px 0}.price{font-size:27px;font-weight:900}.strike{text-decoration:line-through;color:#94a3b8;margin-right:7px}.offer{color:#15803d;font-weight:800}.steps{display:grid;grid-template-columns:repeat(3,1fr);gap:13px}.step{background:#f7fafc;border:1px solid var(--line);border-radius:12px;padding:15px}.step b{display:block;margin-bottom:5px}.chatbox{border:1px solid var(--line);border-radius:14px;overflow:hidden}.chathead{background:#10243d;color:#fff;padding:14px 16px;font-weight:800}.chatbody{padding:16px;background:#f8fafc;min-height:100px}.bubble{background:#fff;border:1px solid var(--line);padding:12px 14px;border-radius:12px;white-space:pre-wrap}.chatcontrols{padding:13px;background:#fff;border-top:1px solid var(--line)}.chatcontrols textarea{width:100%;min-height:85px;padding:12px;border:1px solid #d6deea;border-radius:10px;font:inherit}.chatcontrols .btn{margin-top:9px}.small{font-size:13px;color:var(--muted)}.alert{padding:12px 14px;border-radius:10px;margin-bottom:16px;background:#eff6ff;color:#1e40af}.alert.ok{background:#dcfce7;color:#166534}.alert.err{background:#fef2f2;color:#991b1b}.admin-link{font-size:12px;color:#cbd5e1;text-decoration:none}.admin-wrap{overflow-x:auto}.admin-table{width:100%;border-collapse:collapse;font-size:14px}.admin-table th,.admin-table td{padding:10px;border-bottom:1px solid var(--line);text-align:left;vertical-align:top}.admin-table textarea{min-width:230px;min-height:90px}.admin-table select{padding:7px}.footer{background:#101e32;color:#cbd5e1;padding:24px 0;text-align:center;font-size:13px}
@media(max-width:650px){.card{padding:18px}.steps{grid-template-columns:1fr}.hero{padding:42px 0}.price-row{align-items:flex-start}.admin-table{min-width:850px}}
</style>
</head>
<body>
<header class="top"><div class="wrap nav"><div class="logo">🌐 WEBSITE CREATOR</div><a class="admin-link" href="?admin=1">Admin Login</a></div></header>

<?php if ($isAdminPage): ?>
<main class="wrap">
<section class="card">
<h2>Admin Panel</h2><p class="sub">Customer ke orders aur payment status yahan manage karein.</p>
<?php if (empty($_SESSION['wc_admin'])): ?>
<?php if (isset($_GET['login'])): ?><div class="alert err">Password ghalat hai.</div><?php endif; ?>
<form method="post"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="admin_login">
<div class="field"><label>Admin Password</label><input type="password" name="password" required></div><button class="btn">Login</button>
<p class="small">Default password: ChangeThisAdminPassword! — live hosting par isay zaroor badlein.</p></form>
<?php else: ?>
<div class="price-row"><b>Aaj ke orders</b><span class="price"><?= $todayCount ?> / 1000</span></div>
<p><a class="btn" href="?action=logout">Logout</a></p>
<div class="admin-wrap" id="orders"><table class="admin-table"><thead><tr><th>Order</th><th>Customer</th><th>Prompt</th><th>Price</th><th>Status / Payment</th></tr></thead><tbody>
<?php foreach ($orders as $o): ?>
<tr><td><?= e((string)$o['id']) ?><br><span class="small"><?= e((string)$o['date']) ?></span><?php if (!empty($o['file'])): ?><br><span class="small">Attachment: <?= e((string)$o['file']) ?></span><?php endif; ?></td>
<td><?= e((string)$o['name']) ?><br><?= e((string)$o['phone']) ?></td><td style="white-space:pre-wrap;max-width:360px"><?= e((string)$o['prompt']) ?></td><td>₹<?= (int)$o['price'] ?><br><span class="small"><?= e((string)$o['offer']) ?></span></td>
<td><form method="post"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="update_order"><input type="hidden" name="order_id" value="<?= e((string)$o['id']) ?>">
<select name="status"><?php foreach (['New','In Progress','Completed','Cancelled'] as $s): ?><option <?= ($o['status']??'')===$s?'selected':'' ?>><?= e($s) ?></option><?php endforeach; ?></select><br><select name="payment_status"><?php foreach (['Pending','Paid','Refunded'] as $s): ?><option <?= ($o['payment_status']??'')===$s?'selected':'' ?>><?= e($s) ?></option><?php endforeach; ?></select><br><button class="btn" style="padding:7px 10px;margin-top:5px">Save</button></form></td></tr>
<?php endforeach; ?>
<?php if (!$orders): ?><tr><td colspan="5">Abhi koi order nahi aaya.</td></tr><?php endif; ?>
</tbody></table></div>
<?php endif; ?>
</section></main>
<?php else: ?>

<section class="hero"><div class="wrap">
<h1>Apni Website Banwayein!</h1>
<p>Aap apna idea aur instructions likhein. Hum aapke business ke liye professional website design aur code tayyar karenge.</p>
<a href="#order">Website Banwayein</a>
</div></section>

<main class="wrap">
<?php if ($notice === 'ok'): ?><div class="alert ok">Aapka order receive ho gaya! Aapka Order ID: <?= e((string)($_SESSION['last_order_id'] ?? '')) ?>. Admin aapse rabta karega.</div>
<?php elseif ($notice === 'missing'): ?><div class="alert err">Naam, mobile number aur prompt teeno bharna zaroori hai.</div>
<?php elseif ($notice === 'long'): ?><div class="alert err">Prompt bohat lamba hai. Thora chhota karein.</div>
<?php elseif ($notice === 'limit'): ?><div class="alert err">Aaj ke 1000 orders ki limit poori ho chuki hai. Kal dobara koshish karein.</div>
<?php elseif ($notice === 'error'): ?><div class="alert err">Order save nahi ho saka. Hosting folder ki write permission check karein.</div><?php endif; ?>

<section class="card" id="order">
<h2>1. Apna Website Prompt Likhein</h2>
<p class="sub">Yahan likhein ke aapko kaisi website chahiye aur usmein kya-kya hona chahiye.</p>
<form method="post" enctype="multipart/form-data">
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="submit_order">
<div class="field"><label>Aapka Naam</label><input name="name" required placeholder="Apna naam likhein"></div>
<div class="field"><label>Mobile / WhatsApp Number</label><input name="phone" required inputmode="tel" placeholder="Apna mobile number likhein"></div>
<div class="field"><label>Website ki poori tafseel / Prompt</label><textarea name="prompt" required maxlength="12000" placeholder="Misal: Mujhe apne hospital ke liye professional website chahiye. Home, About, Services, Doctors, Gallery aur Contact pages hon. Website mobile par bhi achhi dikhni chahiye..."></textarea></div>
<div class="field"><label>Logo, Photo ya PDF (Optional)</label><input type="file" name="attachment" accept=".jpg,.jpeg,.png,.webp,.pdf"><div class="small">Maximum 5 MB. JPG, PNG, WebP ya PDF.</div></div>
<button class="btn full" type="submit">Website Banwayein</button>
</form>
</section>

<section class="card">
<h2>2. Is Service Mein Kya Milega?</h2><p class="sub">Aapki di hui instructions ke mutabiq website banane ka process.</p>
<div class="steps">
<div class="step"><b>① Aapka Idea</b><span class="small">Aap website ka prompt aur details bhejein.</span></div>
<div class="step"><b>② Website Tayyar</b><span class="small">Aapki requirements ke mutabiq design aur code banega.</span></div>
<div class="step"><b>③ Preview aur Files</b><span class="small">Website check karke final files aapko di jayengi.</span></div>
</div>
</section>

<section class="card">
<h2>3. Price aur Special Offers</h2>
<div class="price-row"><div><b>Normal Price</b><div class="small">Aam dinon mein</div></div><div class="price">₹2,000</div></div>
<div class="price-row"><div><b>Friday Special Offer</b><div class="small">Har Friday</div></div><div class="offer">₹1,000 · 50% OFF</div></div>
<div class="price-row"><div><b>Eid Special Offer</b><div class="small">Sirf Eid ke muqarrar din</div></div><div class="offer">₹1,000 · 50% OFF</div></div>
<?php if ($offerActive): ?><div class="alert ok">Aaj Special Offer active hai. Aaj ki website price ₹<?= $price ?> hai.</div><?php else: ?><div class="alert">Aaj normal price ₹2,000 hai. Friday aur Eid par ₹1,000 offer active hogi.</div><?php endif; ?>
<p class="small">Note: Eid dates admin ko har saal code mein update karni hongi. Filhal Friday automatic hai.</p>
</section>

<section class="card">
<h2>4. Instructions</h2>
<p>Aap jitni saaf aur poori details likhenge, website utni hi aapki zaroorat ke mutabiq ban sakegi.</p>
<ul>
<li>Business ya website ka naam zaroor likhein.</li>
<li>Kaun-kaun se pages chahiye, batayein.</li>
<li>Apne colours, photos, logo aur contact details dein.</li>
<li>Agar koi example website pasand hai to uska link prompt mein likhein.</li>
<li>Order submit hone ke baad admin aapse rabta karega.</li>
</ul>
</section>

<section class="card" id="ask-ai">
<h2>5. Ask AI – Koi Sawal Hai?</h2>
<p class="sub">Agar aapko samajh nahi aa raha ke prompt mein kya likhna hai, yahan sawal poochhein. AI aapko Roman Urdu mein samjhane mein madad karega.</p>
<div class="chatbox">
<div class="chathead">🤖 Website Assistant</div>
<div class="chatbody" id="chatBody"><div class="bubble">Assalam-o-alaikum! Aap kis tarah ki website banana chahte hain? Apna sawal neeche likhein, main aapko guide karunga.</div></div>
<div class="chatcontrols">
<textarea id="aiQuestion" placeholder="Misal: Mujhe samajh nahi aa raha ke hospital website mein kya likhun..."></textarea>
<button class="btn full" id="askButton" type="button">Ask AI</button>
<div class="small" id="aiStatus">Apna sawal likh kar Ask AI dabayein.</div>
</div></div>
</section>
</main>
<?php endif; ?>
<footer class="footer"><div class="wrap">© <?= date('Y') ?> WEBSITE CREATOR · Aapka idea, hamari mehnat.</div></footer>

<script>
const askButton = document.getElementById('askButton');
if (askButton) {
  askButton.addEventListener('click', async () => {
    const input = document.getElementById('aiQuestion');
    const body = document.getElementById('chatBody');
    const status = document.getElementById('aiStatus');
    const question = input.value.trim();
    if (!question) { status.textContent = 'Pehle apna sawal likhein.'; input.focus(); return; }
    const userBubble = document.createElement('div');
    userBubble.className = 'bubble'; userBubble.style.margin = '0 0 10px auto'; userBubble.style.background = '#ecfdf5';
    userBubble.textContent = question; body.appendChild(userBubble);
    input.value = ''; askButton.disabled = true; status.textContent = 'Jawab tayyar ho raha hai...';
    try {
      const form = new FormData();
      form.append('action','ask_ai');
      form.append('csrf', <?= json_encode(csrf_token()) ?>);
      form.append('question',question);
      const response = await fetch(location.pathname, {method:'POST', body:form});
      const data = await response.json();
      const answer = document.createElement('div'); answer.className = 'bubble'; answer.style.marginTop = '10px';
      answer.textContent = data.reply || 'Maazrat, jawab nahi mil saka.'; body.appendChild(answer);
      status.textContent = 'Jawab mil gaya.';
    } catch (err) { status.textContent = 'Connection masla. Page refresh karke dobara koshish karein.'; }
    finally { askButton.disabled = false; body.scrollTop = body.scrollHeight; }
  });
}
</script>
</body>
</html>
