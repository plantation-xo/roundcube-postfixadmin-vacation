<?php

class mail_vacation extends rcube_plugin
{
    public $task = 'settings';
    private const SECTION = 'mail_vacation';
    private ?array $settings = null;
    private ?PDO $database = null;

    public function init()
    {
        $this->add_texts('localization');
        $this->add_hook('preferences_sections_list', [$this, 'section']);
        $this->add_hook('preferences_list', [$this, 'form']);
        $this->add_hook('preferences_save', [$this, 'save']);
    }

    public function section(array $args): array
    {
        if ($this->username() !== '') {
            $args['list'][self::SECTION] = ['id' => self::SECTION, 'section' => $this->gettext('vacation')];
        }

        return $args;
    }

    public function form(array $args): array
    {
        if ($args['section'] !== self::SECTION) {
            return $args;
        }

        $block = ['name' => $this->gettext('reply')];
        if (empty($args['current'])) {
            $block['content'] = $this->gettext('reply');
        } else {
            try {
                $email = $this->username();
                $db = $this->db();
                $this->requireMailbox($db, $email);
                $rule = $this->query($db, 'SELECT active, activefrom, activeuntil, subject, body
                    FROM vacation WHERE email = ?', [$email])->fetch();
                $today = $db->query('SELECT CURRENT_DATE')->fetchColumn();
                $fields = [
                    '_vacation_enabled' => [$this->gettext('enable'),
                        (new html_inputfield(['type' => 'checkbox', 'name' => '_vacation_enabled',
                            'id' => '_vacation_enabled', 'value' => '1', 'checked' => !empty($rule['active'])]))->show()],
                    '_vacation_from' => [$this->gettext('start'),
                        $this->field('_vacation_from', 'date', substr($rule['activefrom'] ?? $today, 0, 10))],
                    '_vacation_until' => [$this->gettext('end'),
                        $this->field('_vacation_until', 'date', substr($rule['activeuntil'] ?? $today, 0, 10))],
                    '_vacation_subject' => [$this->subjectLabel(),
                        $this->field('_vacation_subject', 'text', $rule['subject'] ?? $this->gettext('defaultsubject'))],
                    '_vacation_body' => [$this->gettext('message'),
                        (new html_textarea(['name' => '_vacation_body', 'id' => '_vacation_body', 'rows' => 7,
                            'class' => 'form-control']))->show($rule['body'] ?? '')],
                ];

                foreach ($fields as $id => [$label, $input]) {
                    $block['options'][$id] = ['title' => html::label($id, $label), 'content' => $input];
                }
            } catch (RuntimeException|DomainException $e) {
                $block['content'] = $this->errorMessage($e);
            }
        }

        $args['blocks'][self::SECTION] = $block;
        return $args;
    }

    public function save(array $args): array
    {
        if ($args['section'] !== self::SECTION) {
            return $args;
        }

        $args['abort'] = true;
        try {
            $enabled = $this->input('_vacation_enabled') === '1';
            $from = $this->input('_vacation_from');
            $until = $this->input('_vacation_until');
            $subject = trim($this->input('_vacation_subject'));
            $body = $this->input('_vacation_body');
            $this->saveRule($this->db(), $this->username(), $enabled, $from, $until, $subject, $body);
            $args['result'] = true;
        } catch (RuntimeException|DomainException $e) {
            $args['result'] = false;
            $args['message'] = $this->errorMessage($e);
        }

        return $args;
    }

    private function saveRule(PDO $db, string $email, bool $enabled, string $from, string $until,
        string $subject, string $body): void
    {
        if ($enabled) {
            if (!$this->dateValid($from) || !$this->dateValid($until) || $from > $until) {
                throw new DomainException('Choose a valid date range ending no later than 18 January 2038.');
            }
            if ($subject === '' || mb_strlen($subject, 'UTF-8') > 255 || preg_match('/[\r\n]/', $subject)
                || trim($body) === '' || strlen($body) > 16000) {
                throw new DomainException('Enter a subject and message. Keep the subject to 255 characters and the message to 16 KB.');
            }
        }

        $db->beginTransaction();
        try {
            $this->requireMailbox($db, $email);
            $alias = $this->query($db, 'SELECT goto, active FROM alias WHERE address = ? FOR UPDATE', [$email])->fetch();
            if (!$alias || !$alias['active']) {
                throw new DomainException('This mailbox does not have an active delivery alias.');
            }

            $rule = $this->query($db, 'SELECT active, activefrom, activeuntil, subject, body FROM vacation WHERE email = ? FOR UPDATE',
                [$email])->fetch();
            $target = str_replace('@', '#', $email) . '@' . $this->settings()['autoreply_domain'];
            $destinations = [];
            $hasVacation = false;
            foreach (explode(',', $alias['goto']) as $destination) {
                if (strcasecmp(trim($destination), $target) === 0) {
                    $hasVacation = true;
                    if (!$enabled) {
                        continue;
                    }
                }
                $destinations[] = $destination;
            }

            if ($enabled && !$hasVacation) {
                $destinations[] = $target;
            }
            $newAlias = implode(',', $destinations);
            if (trim($newAlias) === '') {
                throw new DomainException('This change would remove the mailbox’s last delivery destination.');
            }

            if ($enabled) {
                // Preserve exact timestamps for unchanged dates, including changes made in PostfixAdmin.
                $start = $rule && substr($rule['activefrom'], 0, 10) === $from
                    ? $rule['activefrom'] : $from . ' 00:00:00';
                $end = $rule && substr($rule['activeuntil'], 0, 10) === $until
                    ? $rule['activeuntil'] : $until . ' 23:59:59';
                if ($rule) {
                    if (!$rule['active'] || $rule['subject'] !== $subject
                        || str_replace("\r\n", "\n", $rule['body']) !== str_replace("\r\n", "\n", $body)
                        || $rule['activefrom'] !== $start || $rule['activeuntil'] !== $end) {
                        $this->query($db, 'UPDATE vacation SET active = 1, subject = ?, body = ?, activefrom = ?,
                            activeuntil = ?, modified = CURRENT_TIMESTAMP WHERE email = ?',
                            [$subject, $body, $start, $end, $email]);
                    }
                } else {
                    $domain = substr(strrchr($email, '@'), 1);
                    $this->query($db, "INSERT INTO vacation (email, subject, body, cache, domain, created, active,
                        activefrom, activeuntil, interval_time) VALUES (?, ?, ?, '', ?, CURRENT_TIMESTAMP, 1, ?, ?, 0)",
                        [$email, $subject, $body, $domain, $start, $end]);
                }
                if ($rule && !$rule['active']) {
                    $this->query($db, 'DELETE FROM vacation_notification WHERE on_vacation = ?', [$email]);
                }
            } elseif ($rule && $rule['active']) {
                $this->query($db, 'UPDATE vacation SET active = 0, modified = CURRENT_TIMESTAMP WHERE email = ?', [$email]);
            }

            if ($newAlias !== $alias['goto']) {
                $this->query($db, 'UPDATE alias SET goto = ?, modified = CURRENT_TIMESTAMP WHERE address = ?',
                    [$newAlias, $email]);
            }
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    private function requireMailbox(PDO $db, string $email): void
    {
        if ($email === '' || !$this->query($db, 'SELECT 1 FROM mailbox WHERE username = ? AND active = 1',
                [$email])->fetchColumn()) {
            throw new DomainException('Vacation settings are unavailable for this mailbox.');
        }
    }

    private function username(): string
    {
        $user = rcmail::get_instance()->user;
        $email = $user ? (string) $user->get_username() : '';
        return filter_var($email, FILTER_VALIDATE_EMAIL) ? strtolower($email) : '';
    }

    private function subjectLabel(): string
    {
        $locale = $_SESSION['language'] ?? 'en_US';
        if (in_array($locale, ['ber', 'kab'], true)) {
            return $this->gettext('subject');
        }
        return rcmail::get_instance()->gettext('subject');
    }

    private function input(string $key): string
    {
        // The core settings save action validates the request token. These are plain-text values.
        return isset($_POST[$key]) && is_string($_POST[$key]) ? $_POST[$key] : '';
    }

    private function field(string $name, string $type, string $value): string
    {
        return (new html_inputfield(['type' => $type, 'id' => $name, 'name' => $name,
            'class' => 'form-control']))->show($value);
    }

    private function dateValid(string $date): bool
    {
        return preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $date, $m)
            && $date >= '2000-01-01' && $date <= '2038-01-18'
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    private function db(): PDO
    {
        if ($this->database === null) {
            $config = $this->settings();
            $this->database = new PDO(
                $config['dsn'],
                $config['user'],
                $config['password'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
            );
        }
        return $this->database;
    }

    private function settings(): array
    {
        if ($this->settings === null) {
            $path = '/etc/roundcube/mail-vacation-db.php';
            $config = is_readable($path) ? require $path : null;
            if (!is_array($config) || !isset($config['dsn'], $config['user'], $config['password'], $config['autoreply_domain'])
                || !str_starts_with($config['dsn'], 'mysql:')
                || !filter_var($config['autoreply_domain'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
                throw new RuntimeException('Missing or invalid vacation plugin configuration');
            }
            $this->settings = $config;
        }

        return $this->settings;
    }

    private function query(PDO $db, string $sql, array $params): PDOStatement
    {
        $statement = $db->prepare($sql);
        $statement->execute($params);
        return $statement;
    }

    private function errorMessage(RuntimeException|DomainException $e): string
    {
        if ($e instanceof DomainException) {
            return $e->getMessage();
        }

        rcube::write_log('errors', 'Mail vacation settings failed (' . $e->getCode() . ')');
        return 'Vacation settings could not be saved or loaded. Please try again later.';
    }
}
