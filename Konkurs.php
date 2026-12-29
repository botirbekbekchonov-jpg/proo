<?php
// Konkurs (giveaway) bot. PHP 8+, curl, pdo_sqlite.
// Webhook: https://SAYT/konkurs_bot.php?setup=SECRET
const TOKEN  = '8893878648:AAFfb2TjbwRUFkjaPsxYLwFYOKNtADb9nOI';          // @BotFather bergan token
const SECRET = 'kb_2758b52acb1d81f23ccc1f07';  // o'zingizning maxfiy so'z (A-Z, a-z, 0-9, _ -)
const ADMIN  = 8608660805;                    // Murojaatlar keladigan Telegram ID
const DB     = __DIR__ . '/.ht_konkurs.sqlite';

function api(string $method, array $data = []): array {
    $ch = curl_init('https://api.telegram.org/bot' . TOKEN . '/' . $method);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($data),
    ]);
    $res = curl_exec($ch);
    return json_decode($res ?: '', true) ?: ['ok' => false];
}

function q(string $sql, array $p = []): PDOStatement {
    static $db;
    if (!$db) {
        $db = new PDO('sqlite:' . DB);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec('PRAGMA busy_timeout=5000;
          CREATE TABLE IF NOT EXISTS state(uid INTEGER PRIMARY KEY, step TEXT, data TEXT);
          CREATE TABLE IF NOT EXISTS contest(id INTEGER PRIMARY KEY, owner INTEGER, channel TEXT,
            text TEXT, winners INTEGER, msg INTEGER, active INTEGER DEFAULT 1);
          CREATE TABLE IF NOT EXISTS member(cid INTEGER, uid INTEGER, name TEXT, PRIMARY KEY(cid,uid));
          CREATE TABLE IF NOT EXISTS battle(id INTEGER PRIMARY KEY, owner INTEGER, channel TEXT, text TEXT, active INTEGER DEFAULT 1);
          CREATE TABLE IF NOT EXISTS player(id INTEGER PRIMARY KEY, bid INTEGER, uid INTEGER, name TEXT, msg INTEGER, UNIQUE(bid,uid));
          CREATE TABLE IF NOT EXISTS vote(bid INTEGER, voter INTEGER, pid INTEGER, PRIMARY KEY(bid,voter));
          CREATE TABLE IF NOT EXISTS user(uid INTEGER PRIMARY KEY, name TEXT, points INTEGER DEFAULT 0, streak INTEGER DEFAULT 0, bonus TEXT, game TEXT, quizday TEXT);
          CREATE TABLE IF NOT EXISTS promo(code TEXT PRIMARY KEY, pts INTEGER, qty INTEGER);
          CREATE TABLE IF NOT EXISTS used(code TEXT, uid INTEGER, PRIMARY KEY(code,uid));
          CREATE TABLE IF NOT EXISTS item(id INTEGER PRIMARY KEY, name TEXT, price INTEGER);
          CREATE TABLE IF NOT EXISTS quiz(day TEXT PRIMARY KEY, question TEXT, answer TEXT);
          CREATE TABLE IF NOT EXISTS must(channel TEXT PRIMARY KEY);');
    }
    $s = $db->prepare($sql);
    $s->execute($p);
    return $s;
}

function send($chat, string $text, ?array $kb = null): array {
    $d = ['chat_id' => $chat, 'text' => $text, 'parse_mode' => 'HTML'];
    if ($kb) $d['reply_markup'] = $kb;
    return api('sendMessage', $d);
}

function setState(int $uid, ?string $step, array $data = []): void {
    if ($step === null) q('DELETE FROM state WHERE uid=?', [$uid]);
    else q('REPLACE INTO state VALUES(?,?,?)', [$uid, $step, json_encode($data)]);
}

function isMember(string $channel, int $uid): bool {
    $r = api('getChatMember', ['chat_id' => $channel, 'user_id' => $uid]);
    return in_array($r['result']['status'] ?? '', ['creator', 'administrator', 'member']);
}

function isAdmin(string $channel, int $uid): bool {
    $r = api('getChatMember', ['chat_id' => $channel, 'user_id' => $uid]);
    return in_array($r['result']['status'] ?? '', ['creator', 'administrator']);
}

function joinKb(int $id, int $count): array {
    return ['inline_keyboard' => [[['text' => "🎁 Qatnashish ($count)", 'callback_data' => "join:$id"]]]];
}

function voteKb(int $pid, int $n): array {
    return ['inline_keyboard' => [[['text' => "❤️ Ovoz berish ($n)", 'callback_data' => "vote:$pid"]]]];
}

function mention($uid, string $name): string {
    return '<a href="tg://user?id=' . $uid . '">' . htmlspecialchars($name) . '</a>';
}

function addPoints(int $uid, int $n): void {
    q('UPDATE user SET points=points+? WHERE uid=?', [$n, $uid]);
}

function missing(int $uid): array {
    $all = q('SELECT channel FROM must')->fetchAll(PDO::FETCH_COLUMN);
    return array_filter($all, fn($ch) => !isMember($ch, $uid));
}

// ---- Webhook o'rnatish ----
if (isset($_GET['setup'])) {
    if (!hash_equals(SECRET, (string)$_GET['setup'])) { http_response_code(403); exit; }
    $url = 'https://' . $_SERVER['HTTP_HOST'] . strtok($_SERVER['REQUEST_URI'], '?');
    exit(json_encode(api('setWebhook', ['url' => $url, 'secret_token' => SECRET])));
}
if (!hash_equals(SECRET, $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '')) {
    http_response_code(403);
    exit;
}
date_default_timezone_set('Asia/Tashkent');
$u = json_decode(file_get_contents('php://input'), true);

// ---- Tugmalar ----
if ($cb = $u['callback_query'] ?? null) {
    $uid = $cb['from']['id'];
    [$act, $id] = explode(':', $cb['data']) + [1 => 0];

    if ($act === 'check') {
        $ok = !missing($uid);
        api('answerCallbackQuery', ['callback_query_id' => $cb['id'], 'text' => $ok ? 'Tasdiqlandi ✅ /start bosing' : "Hali hamma kanalga obuna bo'lmadingiz.", 'show_alert' => true]);
        exit;
    }
    if ($act === 'unmust' && $uid === ADMIN) {
        q('DELETE FROM must WHERE rowid=?', [$id]);
        api('answerCallbackQuery', ['callback_query_id' => $cb['id'], 'text' => "O'chirildi"]);
        exit;
    }
    if ($act === 'cancel') {
        setState($uid, null);
        api('answerCallbackQuery', ['callback_query_id' => $cb['id'], 'text' => 'Bekor qilindi']);
        exit;
    }
    if ($act === 'buy') {
        $it = q('SELECT * FROM item WHERE id=?', [$id])->fetch(PDO::FETCH_ASSOC);
        $ok = $it && q('UPDATE user SET points=points-? WHERE uid=? AND points>=?', [$it['price'], $uid, $it['price']])->rowCount();
        if ($ok) send(ADMIN, "🛒 Xarid: " . mention($uid, $cb['from']['first_name']) . " — " . htmlspecialchars($it['name']));
        api('answerCallbackQuery', ['callback_query_id' => $cb['id'], 'text' => $ok ? "Sotib olindi! Admin bog'lanadi." : 'Ball yetarli emas.', 'show_alert' => true]);
        exit;
    }
    if ($act === 'vote') {
        $pl = q('SELECT p.*, b.channel, b.active FROM player p JOIN battle b ON b.id=p.bid WHERE p.id=?', [$id])->fetch(PDO::FETCH_ASSOC);
        $t = "Battle tugagan.";
        if ($pl && $pl['active']) {
            if (!isMember($pl['channel'], $uid)) $t = "Avval {$pl['channel']} kanaliga obuna bo'ling!";
            elseif (!q('INSERT OR IGNORE INTO vote VALUES(?,?,?)', [$pl['bid'], $uid, $id])->rowCount()) $t = "Siz bu battle'da ovoz bergansiz.";
            else {
                $n = (int)q('SELECT COUNT(*) FROM vote WHERE pid=?', [$id])->fetchColumn();
                api('editMessageReplyMarkup', ['chat_id' => $pl['channel'], 'message_id' => $pl['msg'], 'reply_markup' => voteKb((int)$id, $n)]);
                $t = "Ovozingiz qabul qilindi ✅";
            }
        }
        api('answerCallbackQuery', ['callback_query_id' => $cb['id'], 'text' => $t, 'show_alert' => true]);
        exit;
    }
    if ($act === 'bend') {
        $b = q('SELECT * FROM battle WHERE id=?', [$id])->fetch(PDO::FETCH_ASSOC);
        if ($b && $uid == $b['owner'] && isAdmin($b['channel'], $uid)
            && q('UPDATE battle SET active=0 WHERE id=? AND active=1', [$id])->rowCount()) {
            $top = q('SELECT p.uid, p.name, COUNT(v.voter) n FROM player p LEFT JOIN vote v ON v.pid=p.id WHERE p.bid=? GROUP BY p.id ORDER BY n DESC LIMIT 3', [$id])->fetchAll(PDO::FETCH_ASSOC);
            $res = "🏆 <b>Battle natijalari:</b>";
            foreach ($top as $i => $r) $res .= "\n" . ($i + 1) . ". " . mention($r['uid'], $r['name']) . " — {$r['n']} ovoz";
            send($b['channel'], $top ? $res : "Battle'da qatnashchi bo'lmadi.");
        }
        api('answerCallbackQuery', ['callback_query_id' => $cb['id'], 'text' => 'Bajarildi']);
        exit;
    }
    $c = q('SELECT * FROM contest WHERE id=?', [$id])->fetch(PDO::FETCH_ASSOC);
    $answer = function (string $t) use ($cb) {
        api('answerCallbackQuery', ['callback_query_id' => $cb['id'], 'text' => $t, 'show_alert' => true]);
    };

    if (!$c || !$c['active']) { $answer('Konkurs tugagan.'); exit; }

    if ($act === 'join') {
        if (!isMember($c['channel'], $uid)) { $answer("Avval {$c['channel']} kanaliga obuna bo'ling!"); exit; }
        $new = q('INSERT OR IGNORE INTO member VALUES(?,?,?)', [$id, $uid, $cb['from']['first_name']])->rowCount();
        if (!$new) { $answer('Siz allaqachon qatnashyapsiz ✅'); exit; }
        $n = (int)q('SELECT COUNT(*) FROM member WHERE cid=?', [$id])->fetchColumn();
        api('editMessageReplyMarkup', ['chat_id' => $c['channel'], 'message_id' => $c['msg'], 'reply_markup' => joinKb((int)$id, $n)]);
        $answer("Siz konkursga qo'shildingiz 🎉");
    } elseif ($act === 'end') {
        if ($uid != $c['owner'] || !isAdmin($c['channel'], $uid)) { $answer("Ruxsat yo'q."); exit; }
        // Ikki marta bosilsa, faqat bittasi o'tadi
        if (!q('UPDATE contest SET active=0 WHERE id=? AND active=1', [$id])->rowCount()) exit;
        $all = q('SELECT uid,name FROM member WHERE cid=?', [$id])->fetchAll(PDO::FETCH_ASSOC);
        // cryptographically secure aralashtirish
        for ($i = count($all) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$all[$i], $all[$j]] = [$all[$j], $all[$i]];
        }
        $list = [];
        foreach ($all as $m) {
            if (count($list) >= $c['winners']) break;
            if (!isMember($c['channel'], (int)$m['uid'])) continue; // chiqib ketganlar hisoblanmaydi
            $list[] = (count($list) + 1) . '. <a href="tg://user?id=' . $m['uid'] . '">' . htmlspecialchars($m['name']) . '</a>';
        }
        $res = $list ? "🏆 <b>G'oliblar:</b>\n" . implode("\n", $list) : "Qatnashchilar yo'q.";
        send($c['channel'], $res);
        api('editMessageReplyMarkup', ['chat_id' => $c['channel'], 'message_id' => $c['msg']]);
        $answer('Konkurs yakunlandi.');
    }
    exit;
}

// ---- Xabarlar ----
$m = $u['message'] ?? null;
if (!$m || ($m['chat']['type'] ?? '') !== 'private') exit;
$uid = $m['from']['id'];
$text = trim($m['text'] ?? '');
$btn = fn(string $t, string $style = 'success') => ['text' => $t, 'style' => $style];
$menu = ['resize_keyboard' => true, 'keyboard' => [
    [$btn('Battle yaratish'), $btn('KONKURS yaratish')],
    [$btn('Mening battlelarim'), $btn('Mening konkurslarim')],
    [$btn('Profil'), $btn('🎖 Reyting')],
    [$btn('Menyu'), $btn('Til')],
    [$btn('Murojaat', 'danger'), $btn("Qo'llanma", 'danger')],
]];
$bonus = ['resize_keyboard' => true, 'keyboard' => [
    [$btn('Kunlik bonus'), $btn("🎰 Omad o'yini")],
    [$btn('Kunlik viktorina'), $btn("Ball do'koni", 'danger')],
    [$btn('Promokod', 'danger'), $btn("Do'stlarga ulashib ball olish", 'danger')],
    [$btn('🎖 Reyting'), $btn('Profil')],
    [$btn('Bosh menyu')],
]];
$adm = ['resize_keyboard' => true, 'keyboard' => [
    [$btn('📊 Statistika'), $btn('📋 Kanallar')],
    [$btn('✍️ Xabar yuborish'), $btn('🎟 Promokod qo\'shish')],
    [$btn('🛒 Mahsulot qo\'shish'), $btn('❓ Viktorina qo\'shish')],
    [$btn('📢 Majburiy kanal')],
    [$btn('Bosh menyu', 'danger')],
]];
$buttons = array_column(array_merge(...$menu['keyboard'], ...$bonus['keyboard'], ...$adm['keyboard']), 'text');
if (in_array($text, $buttons, true)) setState($uid, null);

$today = date('Y-m-d');
$isNew = q('INSERT OR IGNORE INTO user(uid,name) VALUES(?,?)', [$uid, $m['from']['first_name']])->rowCount();
if (preg_match('/^\/start r_(\d+)$/', $text, $mm)) {
    if ($isNew && (int)$mm[1] !== $uid) { addPoints((int)$mm[1], 10); send((int)$mm[1], "Do'stingiz qo'shildi: +10 ball"); }
    $text = '/start';
}
$me = q('SELECT * FROM user WHERE uid=?', [$uid])->fetch(PDO::FETCH_ASSOC);
if ($uid !== ADMIN && ($need = missing($uid))) {
    $kb = [];
    foreach ($need as $ch) $kb[] = [['text' => "📢 $ch", 'url' => 'https://t.me/' . ltrim($ch, '@')]];
    $kb[] = [['text' => '✅ Tekshirish', 'callback_data' => 'check:0', 'style' => 'success']];
    send($uid, "Botdan foydalanish uchun kanallarga obuna bo'ling:", ['inline_keyboard' => $kb]);
    exit;
}
if ($text === 'Menyu') { send($uid, "🎁 <b>Bonus menyu</b>\n🪙 Ballaringiz: {$me['points']}  🔥 Seriya: {$me['streak']} kun", $bonus); exit; }
if ($text === 'Kunlik bonus') {
    $streak = $me['bonus'] === date('Y-m-d', strtotime('-1 day')) ? $me['streak'] + 1 : 1;
    $n = 5 + min($streak, 7);
    $ok = q('UPDATE user SET bonus=?, streak=?, points=points+? WHERE uid=? AND bonus IS NOT ?', [$today, $streak, $n, $uid, $today])->rowCount();
    send($uid, $ok ? "+$n ball 🎉 Seriya: $streak kun" : 'Bugungi bonus olingan.');
    exit;
}
if ($text === "🎰 Omad o'yini") {
    if (!q('UPDATE user SET game=? WHERE uid=? AND game IS NOT ?', [$today, $uid, $today])->rowCount()) { send($uid, 'Ertaga qayta urinib ko\'ring.'); exit; }
    $v = api('sendDice', ['chat_id' => $uid, 'emoji' => '🎰'])['result']['dice']['value'] ?? 0;
    $n = $v == 64 ? 50 : (in_array($v, [1, 22, 43]) ? 25 : 2);
    addPoints($uid, $n);
    send($uid, "+$n ball");
    exit;
}
if ($text === 'Kunlik viktorina') {
    $qz = q('SELECT * FROM quiz WHERE day=?', [$today])->fetch(PDO::FETCH_ASSOC);
    if (!$qz || $me['quizday'] === $today) send($uid, "Hozircha savol yo'q yoki javob bergansiz.");
    else { setState($uid, 'quizans'); send($uid, "❓ " . htmlspecialchars($qz['question']) . "\nBitta urinish."); }
    exit;
}
if ($text === "Ball do'koni") {
    $kb = [];
    foreach (q('SELECT * FROM item')->fetchAll(PDO::FETCH_ASSOC) as $i) $kb[] = [['text' => "{$i['name']} — {$i['price']} ball", 'callback_data' => "buy:{$i['id']}"]];
    send($uid, $kb ? "🛒 Do'kon. Ballaringiz: {$me['points']}" : "Do'kon hozircha bo'sh.", $kb ? ['inline_keyboard' => $kb] : null);
    exit;
}
if ($text === 'Promokod') { setState($uid, 'promo'); send($uid, 'Promokodni yuboring.'); exit; }
if ($text === "Do'stlarga ulashib ball olish") {
    $bot = api('getMe')['result']['username'] ?? '';
    send($uid, "Har bir yangi do'st uchun 10 ball:\nhttps://t.me/$bot?start=r_$uid");
    exit;
}
if ($text === '🎖 Reyting') {
    $res = "🎖 <b>Top 10</b>";
    foreach (q('SELECT name,points FROM user ORDER BY points DESC LIMIT 10')->fetchAll(PDO::FETCH_ASSOC) as $i => $r)
        $res .= "\n" . ($i + 1) . ". " . htmlspecialchars($r['name']) . " — {$r['points']}";
    send($uid, $res);
    exit;
}
if ($uid === ADMIN) {
    $chs = q('SELECT channel FROM contest UNION SELECT channel FROM battle')->fetchAll(PDO::FETCH_COLUMN);
    $cancel = ['inline_keyboard' => [[['text' => '❌ Bekor qilish', 'callback_data' => 'cancel:0', 'style' => 'danger']]]];
    if ($text === '/admin') { setState($uid, null); send($uid, '🛠 <b>Admin panel</b>', $adm); exit; }
    if ($text === '📊 Statistika') {
        $n = fn(string $t) => q("SELECT COUNT(*) FROM $t")->fetchColumn();
        send($uid, "👥 Foydalanuvchilar: {$n('user')}\n⚔️ Battlelar: {$n('battle')}\n🏆 Konkurslar: {$n('contest')}\n📋 Kanallar: " . count($chs));
        exit;
    }
    if ($text === '📋 Kanallar') { send($uid, "📋 Ulangan kanallar: " . count($chs) . "\n" . implode("\n", $chs)); exit; }
    if ($text === '✍️ Xabar yuborish') $text = '/send';
    if ($text === '📢 Majburiy kanal') {
        $kb = [];
        foreach (q('SELECT rowid AS id, channel FROM must')->fetchAll(PDO::FETCH_ASSOC) as $r) $kb[] = [['text' => "❌ {$r['channel']}", 'callback_data' => "unmust:{$r['id']}"]];
        if ($kb) send($uid, "O'chirish uchun bosing:", ['inline_keyboard' => $kb]);
        setState($uid, 'adm', ['cmd' => '/kanal']);
        send($uid, "Qo'shish uchun kanal yuboring: @kanalim\nAvval botni kanalga admin qiling.", $cancel);
        exit;
    }
    $asks = [
        "🎟 Promokod qo'shish" => ['/promo', 'Yozing: KOD BALL SONI'],
        "🛒 Mahsulot qo'shish" => ['/item', 'Yozing: Nomi | narx'],
        "❓ Viktorina qo'shish" => ['/quiz', 'Yozing: Savol | javob'],
    ];
    if (isset($asks[$text])) { setState($uid, 'adm', ['cmd' => $asks[$text][0]]); send($uid, $asks[$text][1], $cancel); exit; }
    $st = q('SELECT * FROM state WHERE uid=?', [$uid])->fetch(PDO::FETCH_ASSOC);
    if ($st && $st['step'] === 'adm' && !in_array($text, $buttons, true) && $text !== '/cancel') {
        $text = json_decode($st['data'], true)['cmd'] . ' ' . $text;
        if (!preg_match('/^(\/promo \S+ \d+ \d+|\/item .+\|\s*\d+|\/quiz .+\|.+|\/kanal @\w{4,32})$/u', $text)) { send($uid, "Format noto'g'ri, qayta yozing.", $cancel); exit; }
        setState($uid, null);
    }
    if (preg_match('/^\/kanal (@\w{4,32})$/', $text, $mm)) {
        if (!isAdmin($mm[1], (int)TOKEN)) send($uid, "Bot bu kanalda admin emas.");
        else { q('INSERT OR IGNORE INTO must VALUES(?)', [$mm[1]]); send($uid, "Majburiy kanal qo'shildi ✅"); }
        exit;
    }
    if ($text === '/send') { setState($uid, 'bc'); send($uid, "✍️ Xabarni yuboring (matn, rasm, video).", $cancel); exit; }
    if (preg_match('/^\/promo (\S+) (\d+) (\d+)$/', $text, $mm)) { q('REPLACE INTO promo VALUES(?,?,?)', [$mm[1], $mm[2], $mm[3]]); send($uid, 'Promokod saqlandi ✅'); exit; }
    if (preg_match('/^\/item (.+)\|\s*(\d+)$/u', $text, $mm)) { q('INSERT INTO item(name,price) VALUES(?,?)', [trim($mm[1]), $mm[2]]); send($uid, "Mahsulot qo'shildi ✅"); exit; }
    if (preg_match('/^\/quiz (.+)\|(.+)$/u', $text, $mm)) { q('REPLACE INTO quiz VALUES(?,?,?)', [$today, trim($mm[1]), trim($mm[2])]); send($uid, 'Savol saqlandi ✅'); exit; }
    if (($s0 = q('SELECT step FROM state WHERE uid=?', [$uid])->fetchColumn()) === 'bc' && !in_array($text, $buttons, true) && $text !== '/cancel') {
        setState($uid, null);
        $ok = 0;
        foreach ($chs as $ch) $ok += (int)(api('copyMessage', ['chat_id' => $ch, 'from_chat_id' => $uid, 'message_id' => $m['message_id']])['ok'] ?? false);
        send($uid, "✅ Xabar yuborish tugadi: $ok/" . count($chs));
        exit;
    }
}

// Battle'ga qatnashish: t.me/bot?start=b_ID
if (preg_match('/^\/start b_(\d+)$/', $text, $mm)) {
    setState($uid, null);
    $b = q('SELECT * FROM battle WHERE id=? AND active=1', [$mm[1]])->fetch(PDO::FETCH_ASSOC);
    if (!$b) send($uid, 'Battle tugagan.', $menu);
    elseif (!isMember($b['channel'], $uid)) send($uid, "Avval {$b['channel']} kanaliga obuna bo'ling va havolani qayta bosing.");
    elseif (!q('INSERT OR IGNORE INTO player(bid,uid,name) VALUES(?,?,?)', [$b['id'], $uid, $m['from']['first_name']])->rowCount()) send($uid, 'Siz allaqachon qatnashyapsiz.', $menu);
    else {
        $pid = (int)q('SELECT last_insert_rowid()')->fetchColumn();
        $post = send($b['channel'], "⚔️ Qatnashchi: " . mention($uid, $m['from']['first_name']), voteKb($pid, 0));
        if ($post['ok'] ?? false) {
            q('UPDATE player SET msg=? WHERE id=?', [$post['result']['message_id'], $pid]);
            send($uid, "Qo'shildingiz ✅ Kanalda ovoz yig'ing: {$b['channel']}", $menu);
        } else {
            q('DELETE FROM player WHERE id=?', [$pid]);
            send($uid, "Kanalga yozib bo'lmadi.", $menu);
        }
    }
    exit;
}
if ($text === '/start' || $text === '/cancel' || $text === 'Bosh menyu') {
    setState($uid, null);
    send($uid, "Salom! Botni kanalingizga <b>admin</b> qiling va menyudan tanlang.", $menu);
    exit;
}
if ($text === 'Battle yaratish') {
    setState($uid, 'channel', ['type' => 'battle']);
    send($uid, "Kanal username'ini yuboring (@kanalim)\nBekor qilish: /cancel");
    exit;
}
if ($text === 'Mening battlelarim') {
    $rows = q('SELECT * FROM battle WHERE owner=? AND active=1', [$uid])->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) send($uid, "Faol battle yo'q.");
    foreach ($rows as $b) send($uid, "#{$b['id']} — {$b['channel']}", ['inline_keyboard' => [[['text' => '🏁 Yakunlash', 'callback_data' => "bend:{$b['id']}"]]]]);
    exit;
}
if ($text === 'Profil') {
    $k = q('SELECT COUNT(*) FROM contest WHERE owner=?', [$uid])->fetchColumn();
    $b = q('SELECT COUNT(*) FROM battle WHERE owner=?', [$uid])->fetchColumn();
    send($uid, "👤 ID: <code>$uid</code>\n🏆 Konkurslar: $k\n⚔️ Battlelar: $b\n🪙 Ballar: " . q('SELECT points FROM user WHERE uid=?', [$uid])->fetchColumn());
    exit;
}
if ($text === 'Til') { send($uid, "Hozircha faqat o'zbek tili."); exit; }
if ($text === "Qo'llanma") {
    send($uid, "1. Botni kanalga admin qiling.\n2. Battle yoki Konkurs yarating.\n3. Yakunlash uchun «Mening ...» bo'limiga kiring.");
    exit;
}
if ($text === 'Murojaat') { setState($uid, 'support'); send($uid, 'Xabaringizni yozing. Bekor qilish: /cancel'); exit; }
// Admin javobi: murojaatga "reply" qiladi
if ($uid === ADMIN && preg_match('/^ID:(\d+)/', $m['reply_to_message']['text'] ?? '', $mm) && $text !== '') {
    send((int)$mm[1], "💬 Admin javobi:\n" . htmlspecialchars($text));
    exit;
}
if ($text === 'KONKURS yaratish') {
    setState($uid, 'channel');
    send($uid, "Kanal username'ini yuboring (masalan: @kanalim)\nBekor qilish: /cancel");
    exit;
}
if ($text === 'Mening konkurslarim') {
    $rows = q('SELECT * FROM contest WHERE owner=? AND active=1', [$uid])->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) send($uid, "Faol konkurs yo'q.");
    foreach ($rows as $c) {
        send($uid, "#{$c['id']} — {$c['channel']}", ['inline_keyboard' => [[['text' => '🏁 Yakunlash', 'callback_data' => "end:{$c['id']}"]]]]);
    }
    exit;
}

$s = q('SELECT * FROM state WHERE uid=?', [$uid])->fetch(PDO::FETCH_ASSOC);
if (!$s) { send($uid, 'Menyudan tanlang.', $menu); exit; }
$d = json_decode($s['data'], true);

switch ($s['step']) {
    case 'channel':
        if (!preg_match('/^@\w{4,32}$/', $text) || !isAdmin($text, $uid)) {
            send($uid, "Kanal topilmadi yoki siz (yoki bot) admin emassiz. Qayta yuboring.");
            break;
        }
        $battle = ($d['type'] ?? '') === 'battle';
        setState($uid, $battle ? 'btext' : 'text', ['channel' => $text]);
        send($uid, "Matnni yuboring (sovrin, shartlar, muddat).");
        break;
    case 'btext':
        if ($text === '' || mb_strlen($text) > 3500) { send($uid, 'Faqat matn yuboring (3500 belgigacha).'); break; }
        if (!isAdmin($d['channel'], $uid)) { send($uid, "Siz kanal admini emassiz."); break; }
        q('INSERT INTO battle(owner,channel,text) VALUES(?,?,?)', [$uid, $d['channel'], $text]);
        $id = (int)q('SELECT last_insert_rowid()')->fetchColumn();
        $bot = api('getMe')['result']['username'] ?? '';
        $post = send($d['channel'], "⚔️ <b>BATTLE</b>\n" . htmlspecialchars($text),
            ['inline_keyboard' => [[['text' => '⚔️ Qatnashish', 'url' => "https://t.me/$bot?start=b_$id"]]]]);
        if (!($post['ok'] ?? false)) {
            q('DELETE FROM battle WHERE id=?', [$id]);
            send($uid, "Kanalga yozib bo'lmadi. Huquqni bering va matnni qayta yuboring.");
            break;
        }
        setState($uid, null);
        send($uid, "✅ Battle joylandi.", $menu);
        break;
    case 'promo':
        setState($uid, null);
        $pr = q('SELECT * FROM promo WHERE code=?', [$text])->fetch(PDO::FETCH_ASSOC);
        if ($pr && q('INSERT OR IGNORE INTO used VALUES(?,?)', [$text, $uid])->rowCount()) {
            if (q('UPDATE promo SET qty=qty-1 WHERE code=? AND qty>0', [$text])->rowCount()) { addPoints($uid, (int)$pr['pts']); send($uid, "+{$pr['pts']} ball 🎉"); }
            else send($uid, 'Promokod tugagan.');
        } else send($uid, "Promokod noto'g'ri yoki ishlatilgan.");
        break;
    case 'quizans':
        setState($uid, null);
        $qz = q('SELECT * FROM quiz WHERE day=?', [date('Y-m-d')])->fetch(PDO::FETCH_ASSOC);
        if (!$qz || !q('UPDATE user SET quizday=? WHERE uid=? AND quizday IS NOT ?', [$qz['day'], $uid, $qz['day']])->rowCount()) break;
        if (mb_strtolower($text) === mb_strtolower($qz['answer'])) { addPoints($uid, 10); send($uid, "To'g'ri! +10 ball"); }
        else send($uid, "Noto'g'ri.");
        break;
    case 'support':
        if ($text === '') { send($uid, 'Faqat matn yuboring.'); break; }
        $r = send(ADMIN, "ID:$uid\n" . htmlspecialchars(mb_substr($text, 0, 3500)));
        setState($uid, null);
        send($uid, ($r['ok'] ?? false) ? 'Yuborildi ✅' : "Yuborib bo'lmadi.", $menu);
        break;
    case 'text':
        if ($text === '' || mb_strlen($text) > 3500) { send($uid, 'Faqat matn yuboring (3500 belgigacha).'); break; }
        setState($uid, 'winners', $d + ['text' => $text]);
        send($uid, "G'oliblar soni nechta? (1–50)");
        break;
    case 'winners':
        $n = (int)$text;
        if ($n < 1 || $n > 50) { send($uid, '1 dan 50 gacha son yuboring.'); break; }
        if (!isAdmin($d['channel'], $uid)) { send($uid, "Siz kanal admini emassiz."); break; }
        q('INSERT INTO contest(owner,channel,text,winners) VALUES(?,?,?,?)', [$uid, $d['channel'], $d['text'], $n]);
        $id = (int)q('SELECT last_insert_rowid()')->fetchColumn();
        $post = send($d['channel'], htmlspecialchars($d['text']) . "\n\n🏆 G'oliblar soni: $n", joinKb($id, 0));
        if (!($post['ok'] ?? false)) {
            q('DELETE FROM contest WHERE id=?', [$id]);
            send($uid, "Kanalga yozib bo'lmadi. Botga post yozish huquqini bering va sonni qayta yuboring.");
            break;
        }
        q('UPDATE contest SET msg=? WHERE id=?', [$post['result']['message_id'], $id]);
        setState($uid, null);
        send($uid, "✅ Konkurs joylandi. Yakunlash: «Mening konkurslarim».", $menu);
        break;
}
