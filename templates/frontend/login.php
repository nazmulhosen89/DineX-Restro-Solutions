<?php if ( is_user_logged_in() ) : ?>
    <div class="qrrs-login-wrapper" data-theme="dark">
        <div class="qrrs-login-card">
            <div class="qrrs-login-brand">
                <?php the_custom_logo(); ?>
            </div>
            <h2>You are already logged in</h2>
            <p class="qrrs-login-sub">Continue to your dashboard.</p>
            <a href="<?php echo esc_url( home_url( '/restaurant-dashboard/' ) ); ?>" class="btn-login">Go to Dashboard</a>
        </div>
    </div>
<?php else : ?>

<div class="qrrs-login-wrapper" data-theme="dark" id="qrrs-login-wrap">

    <button type="button" class="qrrs-login-theme" id="qrrs-login-theme" aria-label="Light or dark mode">☀️</button>

    <div class="qrrs-login-card">

        <div class="qrrs-login-brand">
            <?php the_custom_logo(); ?>
        </div>

        <h2>Staff Login</h2>
        <p class="qrrs-login-sub">Sign in to manage your restaurant.</p>

        <?php if ( isset($_GET['login']) && $_GET['login'] == 'failed' ) : ?>
            <?php
                $__key = 'qrrs_lm_' . md5( $_SERVER['REMOTE_ADDR'] ?? '' );
                $__lm  = get_transient( $__key );
                if ( $__lm ) delete_transient( $__key );
            ?>
            <div class="error-msg" role="alert">
                <span class="error-ico" aria-hidden="true">!</span>
                <span><?php echo esc_html( $__lm ? $__lm : 'Invalid username or password!' ); ?></span>
            </div>
        <?php endif; ?>

        <form method="POST" action="" autocomplete="on" id="qrrs-login-form">
            <?php wp_nonce_field( 'qrrs_login_action', 'qrrs_login_nonce' ); ?>

            <div class="form-group">
                <label for="log">Username</label>
                <div class="qrrs-input">
                    <span class="qrrs-input-ico" aria-hidden="true">👤</span>
                    <input type="text" name="log" id="log" required placeholder="Enter username" autocomplete="username" autocapitalize="none" spellcheck="false">
                </div>
            </div>

            <div class="form-group">
                <label for="pwd">Password</label>
                <div class="qrrs-input">
                    <span class="qrrs-input-ico" aria-hidden="true">🔒</span>
                    <input type="password" name="pwd" id="pwd" required placeholder="Enter password" autocomplete="current-password">
                    <button type="button" class="qrrs-eye" id="qrrs-eye" aria-label="Show password">👁</button>
                </div>
            </div>

            <div class="qrrs-login-options">
                <label class="qrrs-check">
                    <input type="checkbox" name="rememberme" value="forever"> <span>Keep me signed in</span>
                </label>
                <label class="qrrs-check">
                    <input type="checkbox" id="remember_user"> <span>Remember username</span>
                </label>
            </div>

            <button type="submit" class="btn-login" id="qrrs-login-btn">
                <span class="btn-text">Login to Dashboard</span>
                <span class="btn-spin" aria-hidden="true"></span>
            </button>
        </form>

    </div>
</div>

<script>
(function () {
    var KEY_USER = 'dinex-login-user', KEY_REMEMBER = 'dinex-login-remember-user', KEY_THEME = 'dinex-login-theme';
    var wrap = document.getElementById('qrrs-login-wrap');
    var user = document.getElementById('log');
    var remember = document.getElementById('remember_user');
    var form = document.getElementById('qrrs-login-form');
    var btn = document.getElementById('qrrs-login-btn');
    var eye = document.getElementById('qrrs-eye');
    var pwd = document.getElementById('pwd');
    var themeBtn = document.getElementById('qrrs-login-theme');

    // theme: remembered on this device, otherwise the system setting
    var theme = null;
    try { theme = localStorage.getItem(KEY_THEME); } catch (e) {}
    if (!theme) theme = (window.matchMedia && window.matchMedia('(prefers-color-scheme: light)').matches) ? 'light' : 'dark';
    function applyTheme() {
        wrap.setAttribute('data-theme', theme);
        themeBtn.textContent = theme === 'light' ? '🌙' : '☀️';
    }
    themeBtn.addEventListener('click', function () {
        theme = theme === 'light' ? 'dark' : 'light';
        try { localStorage.setItem(KEY_THEME, theme); } catch (e) {}
        applyTheme();
    });
    applyTheme();

    // remember the username on this device, if the person asks for it
    try {
        if (localStorage.getItem(KEY_REMEMBER) === '1') {
            remember.checked = true;
            var saved = localStorage.getItem(KEY_USER);
            if (saved && !user.value) user.value = saved;
        }
    } catch (e) {}
    form.addEventListener('submit', function () {
        try {
            if (remember.checked) {
                localStorage.setItem(KEY_USER, user.value.trim());
                localStorage.setItem(KEY_REMEMBER, '1');
            } else {
                localStorage.removeItem(KEY_USER);
                localStorage.removeItem(KEY_REMEMBER);
            }
        } catch (e) {}
        btn.classList.add('is-loading');
        btn.disabled = true;
    });
    remember.addEventListener('change', function () {
        if (!remember.checked) { try { localStorage.removeItem(KEY_USER); localStorage.removeItem(KEY_REMEMBER); } catch (e) {} }
    });

    // show or hide the password
    eye.addEventListener('click', function () {
        var show = pwd.type === 'password';
        pwd.type = show ? 'text' : 'password';
        eye.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        eye.classList.toggle('is-on', show);
    });
})();
</script>
<?php endif; ?>