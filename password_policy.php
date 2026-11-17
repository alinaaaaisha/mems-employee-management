<?php
/**
 * password_policy.php - Dasar kata laluan berpusat untuk MEMS.
 *
 * Muatkan selepas config.php:
 *     require_once 'config.php';
 *     require_once 'password_policy.php';
 *
 * Semua halaman yang menerima kata laluan baharu menggunakan fail ini,
 * supaya syarat kekal sama di seluruh sistem. Untuk menukar dasar,
 * ubah pemalar di bawah sahaja.
 */

define('PW_MIN_LENGTH', 8);

/**
 * Kira panjang kata laluan. Guna mb_strlen jika sambungan mbstring
 * dipasang, jika tidak jatuh balik ke strlen. Ini penting kerana
 * mbstring tidak semestinya aktif pada setiap pemasangan XAMPP.
 */
function pwLength($password)
{
    return function_exists('mb_strlen')
        ? mb_strlen($password, 'UTF-8')
        : strlen($password);
}

/**
 * Senarai syarat. Setiap satu ada:
 *   key   - padanan dengan data-rule pada HTML checklist
 *   label - teks dipapar kepada pengguna
 *   test  - fungsi pengesahan sebelah pelayan
 */
function passwordRules()
{
    return [
        [
            'key'   => 'length',
            'label' => PW_MIN_LENGTH . ' characters minimum',
            'test'  => function ($p) { return pwLength($p) >= PW_MIN_LENGTH; },
        ],
        [
            'key'   => 'upper',
            'label' => 'One uppercase letter (A-Z)',
            'test'  => function ($p) { return (bool) preg_match('/[A-Z]/', $p); },
        ],
        [
            'key'   => 'lower',
            'label' => 'One lowercase letter (a-z)',
            'test'  => function ($p) { return (bool) preg_match('/[a-z]/', $p); },
        ],
        [
            'key'   => 'digit',
            'label' => 'One number (0-9)',
            'test'  => function ($p) { return (bool) preg_match('/[0-9]/', $p); },
        ],
        [
            'key'   => 'symbol',
            'label' => 'One symbol (e.g. ! @ # $ % & *)',
            'test'  => function ($p) { return (bool) preg_match('/[^A-Za-z0-9]/', $p); },
        ],
    ];
}

/**
 * Sahkan kata laluan di sebelah pelayan.
 *
 * PENTING: pengesahan JavaScript hanya membantu pengguna. Ia boleh
 * dilangkau (JS dimatikan, atau POST terus). Fungsi inilah yang
 * sebenarnya menguatkuasakan dasar - jangan buang.
 *
 * @return string[] Senarai mesej ralat. Kosong bermakna lulus.
 */
function validatePassword($password)
{
    $errors = [];
    foreach (passwordRules() as $rule) {
        if (!$rule['test']($password)) {
            $errors[] = $rule['label'];
        }
    }
    return $errors;
}

/** Gabungkan ralat menjadi satu ayat untuk dipapar. */
function passwordErrorMessage(array $errors)
{
    if (empty($errors)) {
        return '';
    }
    return 'Password does not meet the requirements. It needs: '
        . implode('; ', $errors) . '.';
}

/**
 * Jana kata laluan sementara yang memenuhi dasar.
 * Digunakan oleh manage_users.php semasa set semula kata laluan.
 */
function generateCompliantPassword()
{
    $upper   = 'ABCDEFGHJKLMNPQRSTUVWXYZ';   // tanpa I dan O
    $lower   = 'abcdefghijkmnpqrstuvwxyz';   // tanpa l dan o
    $digits  = '23456789';                   // tanpa 0 dan 1
    $symbols = '!@#$%&*?';

    $chars = [
        $upper[random_int(0, strlen($upper) - 1)],
        $lower[random_int(0, strlen($lower) - 1)],
        $digits[random_int(0, strlen($digits) - 1)],
        $symbols[random_int(0, strlen($symbols) - 1)],
    ];

    $pool = $upper . $lower . $digits . $symbols;
    while (count($chars) < 12) {
        $chars[] = $pool[random_int(0, strlen($pool) - 1)];
    }

    // Kocok supaya kedudukan aksara tidak boleh diteka
    for ($i = count($chars) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
    }

    return implode('', $chars);
}

// =====================================================================
// Paparan
// =====================================================================

/**
 * Senarai semak langsung. Letakkan selepas medan kata laluan.
 *
 * @param string $inputId  id medan kata laluan
 * @param string $confirmId id medan sahkan kata laluan (pilihan)
 */
function passwordChecklist($inputId, $confirmId = '')
{
    $html  = '<div class="pw-policy" data-for="' . htmlspecialchars($inputId, ENT_QUOTES, 'UTF-8') . '"';
    if ($confirmId !== '') {
        $html .= ' data-confirm="' . htmlspecialchars($confirmId, ENT_QUOTES, 'UTF-8') . '"';
    }
    $html .= '>';

    $html .= '<div class="pw-strength"><span class="pw-strength-bar"></span></div>';
    $html .= '<div class="pw-strength-label">Strength: <strong>-</strong></div>';
    $html .= '<ul class="pw-rules">';

    foreach (passwordRules() as $rule) {
        $html .= '<li data-rule="' . $rule['key'] . '">'
               . '<i class="fas fa-circle"></i> '
               . htmlspecialchars($rule['label'], ENT_QUOTES, 'UTF-8')
               . '</li>';
    }

    if ($confirmId !== '') {
        $html .= '<li data-rule="match"><i class="fas fa-circle"></i> '
               . 'Both passwords match</li>';
    }

    $html .= '</ul></div>';
    return $html;
}

/** CSS + JS untuk senarai semak. Panggil sekali sebelum </body>. */
function passwordPolicyAssets()
{
    $minLength = PW_MIN_LENGTH;
    return <<<HTML
<style>
.pw-policy {
    margin: -0.5rem 0 1rem;
    padding: 0.9rem 1rem;
    background: var(--surface-alt);
    border: 1px solid var(--line);
    border-radius: 10px;
    font-size: 0.82rem;
    text-align: left;
}
.pw-strength {
    height: 6px;
    border-radius: 3px;
    background: var(--line);
    overflow: hidden;
    margin-bottom: 0.4rem;
}
.pw-strength-bar {
    display: block;
    height: 100%;
    width: 0;
    background: var(--danger);
    transition: width 0.25s ease, background 0.25s ease;
}
.pw-strength-label {
    font-size: 0.75rem;
    color: var(--muted);
    margin-bottom: 0.6rem;
}
.pw-strength-label strong { color: var(--ink); }
.pw-rules { list-style: none; margin: 0; padding: 0; }
.pw-rules li {
    display: flex;
    align-items: center;
    gap: 0.5rem;
    padding: 0.2rem 0;
    color: var(--muted);
    transition: color 0.2s ease;
}
.pw-rules li i { font-size: 0.55rem; width: 12px; text-align: center; }
.pw-rules li.ok { color: var(--olive); }
.pw-rules li.ok i { font-size: 0.75rem; }

/* --- butang tunjuk/sembunyi kata laluan --------------------------- */
.pw-field { position: relative; }

.pw-toggle {
    position: absolute;
    top: 50%;
    right: 10px;
    transform: translateY(-50%);
    width: 34px;
    height: 34px;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 0;
    margin: 0;
    border: none;
    background: transparent;
    color: #8a9aa8;
    cursor: pointer;
    border-radius: 8px;
    transition: color 0.2s, background 0.2s;
    z-index: 2;
    line-height: 1;
}
.pw-toggle:hover  { color: var(--rail); background: rgba(47, 107, 255, 0.08); }
.pw-toggle:active { background: rgba(47, 107, 255, 0.16); }
.pw-toggle:focus-visible {
    outline: 2px solid var(--rail);
    outline-offset: 1px;
}
.pw-toggle.is-visible { color: var(--rail); }

/*
 * style.css mengandungi ".input-group i { position: absolute; left: 16px;
 * pointer-events: none; }". Kerana ia pemilih keturunan, ikon di dalam
 * butang kita turut terkena. Peraturan di bawah menulis ganti kesan itu.
 */
.pw-toggle i,
.input-group .pw-toggle i,
.form-group .pw-toggle i {
    position: static;
    left: auto;
    top: auto;
    transform: none;
    pointer-events: none;
    color: inherit;
    font-size: 0.95rem;
}

/* Beri ruang di kanan supaya teks tidak tersembunyi di bawah butang */
.pw-field input { padding-right: 48px !important; }
</style>
<script>
(function () {
    var MIN = $minLength;

    var CHECKS = {
        length: function (v) { return v.length >= MIN; },
        upper:  function (v) { return /[A-Z]/.test(v); },
        lower:  function (v) { return /[a-z]/.test(v); },
        digit:  function (v) { return /[0-9]/.test(v); },
        symbol: function (v) { return /[^A-Za-z0-9]/.test(v); }
    };

    var LEVELS = [
        { label: 'Very weak',  color: 'var(--danger)' },
        { label: 'Weak',       color: 'var(--danger)' },
        { label: 'Fair',       color: 'var(--warn)' },
        { label: 'Good',       color: 'var(--warn)' },
        { label: 'Strong',     color: 'var(--olive)' },
        { label: 'Very strong',color: 'var(--olive)' }
    ];

    function setup(box) {
        var input = document.getElementById(box.getAttribute('data-for'));
        if (!input) { return; }

        var confirmId = box.getAttribute('data-confirm');
        var confirmEl = confirmId ? document.getElementById(confirmId) : null;

        var bar   = box.querySelector('.pw-strength-bar');
        var label = box.querySelector('.pw-strength-label strong');
        var items = box.querySelectorAll('.pw-rules li');

        function render() {
            var value = input.value;
            var passed = 0;
            var total  = 0;

            items.forEach(function (li) {
                var rule = li.getAttribute('data-rule');
                var ok;

                if (rule === 'match') {
                    ok = confirmEl ? (value !== '' && value === confirmEl.value) : true;
                } else {
                    ok = CHECKS[rule] ? CHECKS[rule](value) : true;
                    total++;
                    if (ok) { passed++; }
                }

                li.classList.toggle('ok', ok);
                var icon = li.querySelector('i');
                if (icon) {
                    icon.className = ok ? 'fas fa-circle-check' : 'fas fa-circle';
                }
            });

            // Bonus satu mata jika kata laluan panjang melebihi minimum
            var score = passed;
            if (value.length >= MIN + 4 && passed === total) { score++; }
            if (value === '') { score = 0; }

            var level = LEVELS[Math.min(score, LEVELS.length - 1)];
            bar.style.width = (value === '' ? 0 : (score / LEVELS.length) * 100) + '%';
            bar.style.background = level.color;
            label.textContent = value === '' ? '-' : level.label;
            label.style.color = value === '' ? '' : level.color;
        }

        input.addEventListener('input', render);
        if (confirmEl) { confirmEl.addEventListener('input', render); }
        render();
    }

    // -----------------------------------------------------------------
    // Butang tunjuk/sembunyi kata laluan.
    // Dilampirkan secara automatik kepada SETIAP medan kata laluan pada
    // halaman, jadi tiada markup tambahan diperlukan bagi setiap medan.
    // -----------------------------------------------------------------
    function attachToggle(input) {
        if (input.dataset.pwToggle === 'done') { return; }
        input.dataset.pwToggle = 'done';

        var parent = input.parentNode;

        // Bungkus medan supaya butang boleh diletak secara mutlak.
        // Jika ibu bapa sudah .input-group (position: relative), guna
        // terus tanpa bungkusan tambahan.
        var host;
        if (parent.classList.contains('input-group')) {
            host = parent;
            host.classList.add('pw-field');
        } else {
            host = document.createElement('div');
            host.className = 'pw-field';
            parent.insertBefore(host, input);
            host.appendChild(input);
        }

        var btn = document.createElement('button');
        // type="button" WAJIB - tanpanya butang akan hantar borang.
        btn.type = 'button';
        btn.className = 'pw-toggle';
        btn.setAttribute('aria-label', 'Show password');
        btn.setAttribute('title', 'Show password');
        btn.setAttribute('tabindex', '-1');
        // IKON MENUNJUKKAN KEADAAN, bukan tindakan:
        //   mata bergaris = kata laluan sedang TERSEMBUNYI
        //   mata biasa    = kata laluan sedang DIPAPARKAN
        btn.innerHTML = '<i class="fas fa-eye-slash"></i>';

        btn.addEventListener('click', function () {
            var show = input.type === 'password';
            input.type = show ? 'text' : 'password';

            btn.innerHTML = '<i class="fas fa-eye' + (show ? '' : '-slash') + '"></i>';
            btn.classList.toggle('is-visible', show);

            var text = show ? 'Hide password' : 'Show password';
            btn.setAttribute('aria-label', text);
            btn.setAttribute('title', text);

            // Kekalkan fokus dan kedudukan kursor pengguna
            var pos = input.value.length;
            input.focus();
            try { input.setSelectionRange(pos, pos); } catch (e) {}
        });

        host.appendChild(btn);
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('.pw-policy').forEach(setup);
        document.querySelectorAll('input[type="password"]').forEach(attachToggle);
    });
})();
</script>
HTML;
}
