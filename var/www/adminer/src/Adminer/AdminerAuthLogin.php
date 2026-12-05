<?php

namespace Adminer;

use ReflectionClass;

/**
 * Local aggregated login form for this fork.
 *
 * Combines server list / dynamic servers, optional password-less drivers,
 * and AdminerCustomDriver registration into one plugin.
 *
 * Not an upstream Adminer plugin — do not confuse with login-servers.php
 * (AdminerLoginServers), login-password-less.php (AdminerLoginPasswordLess),
 * or AdminerLoginIp. Keep this class; do not replace it with those plugins.
 *
 * @see https://www.adminer.org/plugins/#use login-servers / login-password-less (upstream, different)
 */
class AdminerAuthLogin extends Plugin
{
    protected static $driverList   = [
        'server' => 'MySQL/MariaDB',
        'sqlite' => 'SQLite',
        'pgsql'  => 'PostgreSQL',
        'oracle' => 'Oracle',
        'mssql'  => 'MS SQL',
    ];

    protected static $basicDrivers = [
        'server' => 'MySQL',
        'sqlite' => 'SQLite',
        'pgsql'  => 'PostgreSQL',
        'oracle' => 'Oracle',
        'mssql'  => 'MS SQL',
    ];
    protected static $passwordLess = [
        'sqlite' => 'ADMINER_SQLITE_PASSWORD',
    ];

    protected $servers             = [];
    protected $dynamic             = true;
    protected $drivers             = [];

    protected $defaultDriver       = null;
    protected $currentDriver       = '';
    protected $save                = false;
    protected $passwordEmpty       = false;
    protected $sessionKey          = 'adminer-server-list';

    protected $passwordHashes      = [];

    protected $translations        = [
        'cs' => ['' => 'V přihlašovacím formuláři zobrazuje předdefinovaný seznam serverů'],
        'de' => ['' => 'Anzeige einer konstanten Serverliste im Anmeldeformular'],
        'pl' => ['' => 'Wyświetlaj stałą listę serwerów w formularzu logowania'],
        'ro' => ['' => 'Afișarea unei liste constante de servere în formularul de conectare'],
        'ja' => ['' => 'ログイン画面に定義済のサーバリストを表示'],
        'hr' => ['' => 'Prikazuje konstantan popis poslužitelja u obrascu za prijavu'],
    ];

    /** Set supported servers.
     * @param array<int|string,array{driver:null|string,name:null|string,server:null|string}|string> $servers       array($description => array("server" => "127.0.0.1", "driver" => "server|pgsql|sqlite|..."))
     * @param string|string[]                                                                        $defaultDriver
     * @param false|string                                                                           $save          save filename
     * @param bool                                                                                   $dynamic       Authorize dynamic login form
     * @param bool                                                                                   $passwordLess  Authorize empty passwords
     * @param AdminerCustomDriver[]                                                                  $customDrivers Custom Driver plugins
     */
    public function __construct($servers = [], $defaultDriver = 'server', $save = false, $dynamic = true, $passwordLess = false, array $customDrivers = [])
    {
        foreach ($customDrivers as $customDriver)
        {
            if ($customDriver instanceof AdminerCustomDriver)
            {
                $customDriver->loadDriver();

                if ($customDriver->available)
                {
                    self::$driverList[$customDriver->key] = $customDriver->name;

                    if ($customDriver->passwordLessKey)
                    {
                        self::$passwordLess[$customDriver->key] = $customDriver->passwordLessKey;
                    }
                }
            }
        }

        /**
         * Master password SQLite db.
         */
        foreach (static::$passwordLess as $passwordLessDriver => $passwordLessKey)
        {
            if ( ! empty(env_get($passwordLessKey, '', false)))
            {
                $this->passwordHashes[$passwordLessDriver] = password_hash(env_get($passwordLessKey, '', false), PASSWORD_DEFAULT);
            }
        }
        $this->passwordEmpty = $passwordLess;
        $this->dynamic       = $dynamic;
        $this->save          = $save;
        $this->drivers       = self::$driverList;

        if (is_array($defaultDriver))
        {
            $this->drivers = [];

            foreach ($defaultDriver as $driver)
            {
                if ('mysql' === strtolower($driver))
                {
                    $driver = 'server';
                }

                if (isset(self::$driverList[$driver]))
                {
                    $this->drivers[$driver] = self::$driverList[$driver];

                    if (isset($_GET[$driver]))
                    {
                        $this->currentDriver = $driver;
                    }
                }
            }

            $defaultDriver = $defaultDriver[0];
        }

        if ('mysql' === strtolower($defaultDriver))
        {
            $defaultDriver = 'server';
        }

        $this->defaultDriver = $defaultDriver;

        if (is_string($save) && is_file($save))
        {
            $saved = @file_get_contents($save);

            if ($saved)
            {
                $saved = @json_decode($saved, true);

                if (is_array($saved))
                {
                    $this->servers = $saved;
                }
            }
        } elseif ( ! empty($_SESSION[$this->sessionKey]))
        {
            $this->servers = $_SESSION[$this->sessionKey];
        } elseif (empty($servers) && ! $dynamic)
        {
            $this->servers = ['MySql' => ['driver' => $defaultDriver, 'server' => '127.0.0.1']];
        }

        foreach ($servers as $i => $item)
        {
            $name   = '';
            $ip     = '';
            $driver = $defaultDriver;

            if (is_string($i))
            {
                $name = $i;
            }

            if (is_string($item))
            {
                $ip = $item;
            } elseif (is_array($item))
            {
                if (isset($item['server']))
                {
                    $ip = $item['server'];
                }

                if (isset($item['name']))
                {
                    $name = $item['name'];
                }

                if (isset($item['driver']))
                {
                    $driver = $item['driver'];
                }

                foreach ($item as $k => $v)
                {
                    if (is_int($k))
                    {
                        if ( ! empty($ip))
                        {
                            $name = $ip;
                        }
                        $ip = $v;
                    }
                }
            }

            if ('mysql' === $driver)
            {
                $driver = 'server';
            }

            if ( ! empty($ip) && empty($name))
            {
                $name = $ip;
            }

            if ($name && $ip)
            {
                $this->servers[$name] = ['server' => $ip, 'driver' => $driver];
            }
        }

        if (isset($_POST['auth']))
        {
            $address = '';

            if ( ! empty($_POST['custom-server']) && ! empty($_POST['custom-server-address']))
            {
                $_POST['auth']['server'] = $_POST['custom-server'];
                $address                 = $_POST['custom-server-address'];
            }

            if (empty($_POST['auth']['driver']))
            {
                $_POST['auth']['driver'] = $defaultDriver;
            }

            if ('mysql' === $_POST['auth']['driver'])
            {
                $_POST['auth']['driver'] = 'server';
            }

            $key     = $_POST['auth']['server'];

            if (empty($address))
            {
                $address = $key;
            }

            if ( ! empty($key))
            {
                if ( ! isset($this->servers[$key]))
                {
                    $this->servers[$key]         = ['driver' => $_POST['auth']['driver'], 'server' => $address];
                    $_SESSION[$this->sessionKey] = $this->servers;

                    if (is_string($save))
                    {
                        @file_put_contents($save, json_encode($this->servers));
                    }
                }

                $this->currentDriver = $_POST['auth']['driver'] = $this->servers[$key]['driver'];
            }

            // Sqlite load db file from server name
            if ('sqlite' === $_POST['auth']['driver'] && empty($_POST['auth']['db']) && isset($this->servers[$_POST['auth']['server']]))
            {
                $server = $this->servers[$_POST['auth']['server']]['server'];

                if (is_file($server))
                {
                    $_POST['auth']['db'] = $server;
                }
            }
        }
    }

    /** Resolve host from the named server entry (SERVER key) for Adminer connect. */
    public function credentials()
    {
        $user = '';

        if ( ! empty($_GET['username']))
        {
            $user = $_GET['username'];
        }
        return [idx(idx($this->servers, SERVER), 'server'), $user, get_password()];
    }

    /**
     * Allow/deny login for the selected named server.
     * Handles env-based password hashes and password-less drivers (fork behaviour).
     *
     * @param mixed $login
     * @param mixed $password
     */
    public function login($login, $password)
    {
        if ( ! isset($this->servers[SERVER]))
        {
            return false;
        }

        $driver = $this->servers[SERVER]['driver'];

        if ( ! empty($this->passwordHashes[$driver]))
        {
            return password_verify($password, $this->passwordHashes[$driver]);
        }

        // password-less drivers / ADMINER_PASSWORDLESS
        if (empty($password))
        {
            return isset(self::$passwordLess[$driver]) || $this->passwordEmpty;
        }
        // Non-empty auth[password]: must accept here. Adminer's default login()
        // returns an error when password_required() is false (e.g. PostgreSQL trust
        // auth), even if a password was submitted — so returning null would ignore it.
        // The real DB credential check still happens in connect via credentials().
        return true;
    }

    /**
     * Custom login form fields: driver select, named/dynamic servers, password UI.
     *
     * @noinspection HtmlUnknownAttribute
     *
     * @param mixed $name
     * @param mixed $heading
     * @param mixed $value
     */
    public function loginFormField($name, $heading, $value)
    {
        if ('username' == $name)
        {
            if (isset(static::$passwordLess[$this->currentDriver ?: $this->defaultDriver]))
            {
                $heading = str_replace('<tr>', '<tr id="username-form" style="display:none;">', $heading);
                $value   = preg_replace('#value="[^"]+"#', 'value=""', $value);
            }
            $heading = str_replace(
                '<tr>',
                '<tr id="username-form">',
                $heading
            );

            // Mid-form CSRF token (max_input_vars). Must be get_token()/input_token(),
            // not raw $_SESSION['token'] — that broke login under Adminer 6.3.1+.
            if (isset($_SESSION['token']))
            {
                $value .= input_token();
            }
        }

        if ('password' == $name)
        {
            if ($this->canHidePassword($this->currentDriver ?: $this->defaultDriver))
            {
                $heading = str_replace(
                    '<tr>',
                    '<tr id="password-form" style="display:none;">',
                    $heading
                );
                $value   = preg_replace('#value="[^"]+"#', 'value=""', $value);
            }

            $heading = str_replace(
                '<tr>',
                '<tr id="password-form">',
                $heading
            );
        }

        if ('driver' == $name)
        {
            if ($this->dynamic)
            {
                if (count($this->drivers) > 1)
                {
                    if (empty(SERVER))
                    {
                        $this->currentDriver = current($this->servers)['driver'];
                    }

                    if (count($this->servers) > 0)
                    {
                        $heading = str_replace(
                            '<tr>',
                            '<tr id="driver-select-form" style="display:none;">',
                            $heading
                        );
                    }

                    $heading          = str_replace(
                        '<tr>',
                        '<tr id="driver-select-form">',
                        $heading
                    );

                    $availableDrivers = [];

                    if (preg_match_all(
                        '#value="([^"]+)"[^>]*[>]([^<]+)#',
                        $value,
                        $matches,
                        PREG_SET_ORDER
                    ))
                    {
                        foreach ($matches as $entry)
                        {
                            $availableDrivers[$entry[1]] = $entry[2];
                        }
                    }

                    $html             = '<select id="driver-select" style="width: 100%;">';

                    foreach (array_keys($availableDrivers) as $value)
                    {
                        if (empty($value))
                        {
                            continue;
                        }

                        if ( ! isset($this->drivers[$value]))
                        {
                            continue;
                        }
                        $label    = self::$driverList[$value];
                        $selected = $value === ($this->currentDriver) ? 'selected' : '';
                        $html .= sprintf('<option %s value="%s">%s</option>', $selected, $value, $label);
                    }
                    $html       .= '</select>';
                    $html       .= sprintf('<input type="hidden" name="auth[driver]" value="%s">', $this->currentDriver);

                    ob_start(); ?>
                    <script <?= nonce(); ?> type="text/javascript">
                        const
                            canHideUser = <?= json_encode(array_keys(static::$passwordLess)); ?>,
                            canHidePass = <?= json_encode($this->canHidePassword()); ?>,
                            /** @type HTMLInputElement */
                            inputValue = document.querySelector('[name="auth[driver]"]');


                        function updateAuthForm() {
                            const
                                userForm = document.getElementById('username-form'),
                                passForm = document.getElementById('password-form'),
                                /** @type HTMLSelectElement*/
                                selectDriver = document.getElementById('driver-select');
                            inputValue.value = selectDriver.value;
                            if (userForm instanceof Element && passForm instanceof Element) {
                                if (canHideUser.includes(inputValue.value)) {
                                    userForm.style.display = "none";
                                    userForm.querySelector("input").value = "";
                                    if (canHidePass[inputValue.value]) {
                                        passForm.style.display = "none";
                                        passForm.querySelector("input").value = "";
                                    }
                                    return;
                                }
                                userForm.style.display = null;
                                passForm.style.display = null;
                            }
                        }

                        addEventListener("DOMContentLoaded", () => {

                            const /** @type HTMLSelectElement*/ driverSelect = document.getElementById('driver-select');
                            driverSelect.onchange = updateAuthForm;
                            driverSelect.form.onsubmit = e => {
                                if (!driverSelect.value) {
                                    e.preventDefault();
                                    alert("Please select a driver first");
                                }
                            };

                        });
                    </script>
                    <?php $html .= ob_get_clean();

                    return $heading . $html;
                }
                return sprintf('<input type="hidden" name="auth[driver]" value="%s">', $this->defaultDriver);
            }
            return '<input type="hidden" name="auth[driver]" value="">';
        }

        if ('server' == $name)
        {
            if ($this->dynamic)
            {
                if (count($this->servers))
                {
                    $html = '<select name="auth[server]" style="width: 100%;">';
                    $html .= optionlist(array_keys($this->servers), SERVER);
                    $html .= '<option value="" id="addCustomServer">Add a Server</option>';
                    $html .= '</select>';
                    $html .= '<input type="text" value="" name="custom-server" style="display: none;" placeholder="localhost" title="Server name">';
                    $html .= '<input type="text" value="" name="custom-server-address" style="display: none;" placeholder="127.0.0.1" title="Server address">';
                } else
                {
                    $html = '<input required type="text" value="" name="custom-server" style="display: block;" placeholder="localhost" title="Server name">';
                    $html .= '<input required type="text" value="" name="custom-server-address" style="display: block;" placeholder="127.0.0.1" title="Server address">';
                }
            } else
            {
                $html = '<select name="auth[server]" style="width: 100%;">';
                $html .= optionlist(array_keys($this->servers), SERVER);
                $html .= '</select>';
            }

            ob_start();
            ?>
            <script <?= nonce(); ?>
                    type="text/javascript">
                document.querySelector(`[name="auth[driver]"]`).onchange = () => {
                };
            </script>
            <?php if ($this->dynamic): ?>
                <script <?= nonce(); ?> type="text/javascript">
                    const
                        selectDriver = document.getElementById('driver-select'),
                        servers = <?= json_encode($this->servers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>,
                        driverForm = document.getElementById('driver-select-form'),
                        inputName = document.querySelector('[name="custom-server"]'),
                        inputAddress = document.querySelector('[name="custom-server-address"]'),
                        sync = () => {
                            inputAddress.value = inputName.value;
                        };


                    if (inputName) {
                        inputName.addEventListener('input', sync);
                        inputAddress.addEventListener("input", () => {
                            inputName.removeEventListener('input', sync);
                        }, {
                            once: true
                        });
                    }


                    document.querySelectorAll('[name="auth[server]"]').forEach(el => {
                        el.addEventListener('change', () => {

                            if (el.options[el.selectedIndex].id === 'addCustomServer') {
                                [inputName, inputAddress].forEach(input => {
                                    input.setAttribute('required', '');
                                    input.style.display = "block";
                                });
                                if (driverForm instanceof Element) {
                                    driverForm.style.display = null;
                                }

                                return;
                            }

                            [inputName, inputAddress].forEach(input => {
                                input.style.display = "none";
                                input.removeAttribute('required');
                                input.value = "";
                            });

                            if (driverForm instanceof Element) {
                                driverForm.style.display = "none";
                            }

                            if (selectDriver) {
                                if (servers[el.value]) {
                                    selectDriver.value = servers[el.value]["driver"];
                                }
                                updateAuthForm();
                            }

                        });
                    });
                </script>
                <?php $html .= ob_get_clean();
            else: ob_start(); ?>
                <script <?= nonce(); ?> type="text/javascript">
                    addEventListener("DOMContentLoaded", () => {
                        const
                            servers = <?= json_encode($this->servers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>,
                            canHideUser = <?= json_encode(array_keys(static::$passwordLess)); ?>,
                            canHidePass = <?= json_encode($this->canHidePassword()); ?>,
                            /** @type HTMLTableRowElement */
                            userForm = document.getElementById("username-form"),
                            /** @type HTMLTableRowElement */
                            passForm = document.getElementById("password-form"),
                            /** @type HTMLSelectElement */
                            serverSelect = document.querySelector('[name="auth[server]"]');

                        serverSelect.addEventListener('change', () => {
                            let name = serverSelect.value,
                                driver = servers[name]["driver"],
                                hideUser = canHideUser.includes(driver),
                                hidePass = canHidePass[driver] ? : false;

                            userForm.querySelector("input").value = passForm.querySelector("input").value = "";
                            userForm.style.display = hideUser ? "none" : null;
                            passForm.style.display = hidePass ? "none" : null;


                        });
                    });
                </script>
                <?php $html .= ob_get_clean();
            endif;

            return $heading . "{$html}\n";
        }

        return $heading . $value;
    }

    /**
     * Whether the password field can be hidden for a driver (password-less / env hash).
     *
     * @param ?string $driver
     *
     * @return array|bool
     */
    protected function canHidePassword($driver = null)
    {
        $values = [];

        foreach (array_keys($this->drivers) as $key)
        {
            if ( ! isset(static::$passwordLess[$key]))
            {
                $values[$key] = false;
                continue;
            }

            $values[$key] = empty($this->passwordHashes[$key]);
        }

        if (null === $driver)
        {
            return $values;
        }

        if ( ! isset($values[$driver]))
        {
            return false;
        }

        return $values[$driver];
    }

    /** Drivers actually loaded in this request (core + custom). */
    protected function getAvailableDrivers()
    {
        static $drivers = null;

        if ( ! $drivers)
        {
            $drivers = [];

            foreach ($GLOBALS as $var)
            {
                if (is_array($var) && isset($var['server']) && false !== stripos($var['server'], 'MySQL') && ! isset($var['username']))
                {
                    $drivers = $var;
                    break;
                }
            }

            // from adminer 5.2
            if (empty($drivers) && class_exists(SqlDriver::class))
            {
                $refl = new ReflectionClass(SqlDriver::class);

                foreach ($refl->getProperties() as $prop)
                {
                    $var = $prop->getValue();

                    if (is_array($var) && isset($var['server']) && false !== stripos($var['server'], 'MySQL'))
                    {
                        $drivers = $var;
                        break;
                    }
                }
            }
        }
        return $drivers;
    }
}
