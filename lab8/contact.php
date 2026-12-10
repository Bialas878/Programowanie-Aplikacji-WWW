<?php
declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;

if (!function_exists('e')) {
    function e(string $tekst): string
    {
        return htmlspecialchars($tekst, ENT_QUOTES, 'UTF-8');
    }
}

function pobierzCsrf(string $kluczSesji): string
{
    if (empty($_SESSION[$kluczSesji]) || !is_string($_SESSION[$kluczSesji])) {
        $_SESSION[$kluczSesji] = bin2hex(random_bytes(32));
    }
    return $_SESSION[$kluczSesji];
}

function sprawdzCsrf(string $kluczSesji): bool
{
    $tokenSesja = $_SESSION[$kluczSesji] ?? null;
    $tokenPost  = $_POST['csrf_token'] ?? null;

    return is_string($tokenSesja)
        && is_string($tokenPost)
        && $tokenSesja !== ''
        && hash_equals($tokenSesja, $tokenPost);
}

/**
 * Wspólna funkcja wysyłająca wiadomość tekstową UTF-8 przez SMTP (Mailpit).
 */
function WyslijSmtp(string $odbiorca, string $temat, string $tresc, ?string $replyTo = null): void
{
    require __DIR__ . '/cfg_mail.php';

    $mail = new PHPMailer(true);
    $mail->CharSet = 'UTF-8';
    $mail->isSMTP();
    $mail->Host = $mailHost;
    $mail->Port = (int) $mailPort;
    $mail->SMTPAuth = false;
    $mail->SMTPAutoTLS = false;
    $mail->Timeout = 5;

    $mail->setFrom($mailFrom, $mailFromName);
    $mail->addAddress($odbiorca);

    if ($replyTo !== null && $replyTo !== '') {
        $mail->addReplyTo($replyTo);
    }

    $mail->isHTML(false);
    $mail->Subject = $temat;
    $mail->Body    = $tresc;

    $mail->send();
}

function PokazKontakt(array $wartosci = [], array $bledy = [], string $sukces = '', string $bladSerwera = ''): void
{
    $csrf = pobierzCsrf('csrf_kontakt');
    $email = $wartosci['email'] ?? '';
    $temat = $wartosci['temat'] ?? '';
    $tresc = $wartosci['tresc'] ?? '';
    ?>
    <section class="panel-sekcja kontakt-sekcja">
        <h2>Wyślij wiadomość</h2>

        <?php if ($sukces !== ''): ?>
            <p class="komunikat-sukces" role="status"><?php echo e($sukces); ?></p>
        <?php endif; ?>

        <?php if ($bladSerwera !== ''): ?>
            <p class="komunikat-blad" role="alert"><?php echo e($bladSerwera); ?></p>
        <?php endif; ?>

        <?php if (!empty($bledy)): ?>
            <ul class="komunikat-blad" role="alert">
                <?php foreach ($bledy as $blad): ?>
                    <li><?php echo e($blad); ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <form method="post" action="index.php?idp=kontakt" class="panel-formularz formularz-kontaktowy">
            <input type="hidden" name="csrf_token" value="<?php echo e($csrf); ?>">

            <label for="kontakt_email">Twój adres e-mail:</label>
            <input
                type="email"
                id="kontakt_email"
                name="email"
                class="pole-formularza"
                required
                value="<?php echo e((string) $email); ?>"
            >

            <label for="kontakt_temat">Temat (3–120 znaków):</label>
            <input
                type="text"
                id="kontakt_temat"
                name="temat"
                class="pole-formularza"
                required
                minlength="3"
                maxlength="120"
                value="<?php echo e((string) $temat); ?>"
            >

            <label for="kontakt_tresc">Wiadomość (10–2000 znaków):</label>
            <textarea
                id="kontakt_tresc"
                name="tresc"
                class="pole-formularza"
                rows="6"
                required
                minlength="10"
                maxlength="2000"
            ><?php echo e((string) $tresc); ?></textarea>

            <button type="submit" class="przycisk-wyslij">Wyślij wiadomość</button>
        </form>
    </section>
    <?php
}

/**
 * Obsługuje POST z formularza kontaktowego.
 * Przy sukcesie zwraca 303 i kończy skrypt.
 */
function WyslijMailKontakt(): array
{
    $wynik = [
        'kodHttp'     => 200,
        'wartosci'    => ['email' => '', 'temat' => '', 'tresc' => ''],
        'bledy'       => [],
        'bladSerwera' => '',
    ];

    if (!sprawdzCsrf('csrf_kontakt')) {
        $wynik['kodHttp'] = 403;
        $wynik['bladSerwera'] = 'Błąd bezpieczeństwa (brak lub nieprawidłowy token CSRF).';
        return $wynik;
    }

    $ostatniaProba = $_SESSION['limit_kontakt'] ?? 0;
    if (is_int($ostatniaProba) && (time() - $ostatniaProba) < 30) {
        $wynik['kodHttp'] = 429;
        $wynik['bladSerwera'] = 'Zbyt wiele prób. Odczekaj 30 sekund przed wysłaniem kolejnej wiadomości.';
        return $wynik;
    }

    $emailRaw = $_POST['email'] ?? null;
    $tematRaw = $_POST['temat'] ?? null;
    $trescRaw = $_POST['tresc'] ?? null;

    if (!is_string($emailRaw) || !is_string($tematRaw) || !is_string($trescRaw)) {
        $wynik['kodHttp'] = 400;
        $wynik['bledy'][] = 'Nieprawidłowy format danych formularza.';
        return $wynik;
    }

    $email = trim($emailRaw);
    $temat = trim($tematRaw);
    $tresc = trim($trescRaw);

    $wynik['wartosci'] = [
        'email' => $email,
        'temat' => $temat,
        'tresc' => $tresc,
    ];

    if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        $wynik['bledy'][] = 'Podaj poprawny adres e-mail.';
    }

    $dlugoscTematu = mb_strlen($temat, 'UTF-8');
    if ($dlugoscTematu < 3 || $dlugoscTematu > 120) {
        $wynik['bledy'][] = 'Temat musi mieć od 3 do 120 znaków.';
    }

    $dlugoscTresci = mb_strlen($tresc, 'UTF-8');
    if ($dlugoscTresci < 10 || $dlugoscTresci > 2000) {
        $wynik['bledy'][] = 'Treść wiadomości musi mieć od 10 do 2000 znaków.';
    }

    if (!empty($wynik['bledy'])) {
        $wynik['kodHttp'] = 400;
        return $wynik;
    }

    try {
        require __DIR__ . '/cfg_mail.php';

        $trescMaila = "Wiadomość z formularza kontaktowego:\n"
            . "Nadawca (Reply-To): {$email}\n"
            . "Temat klienta: {$temat}\n\n"
            . $tresc;

        WyslijSmtp(
            $mailTo,
            'Nowe zapytanie z formularza kontaktowego',
            $trescMaila,
            $email
        );

        $_SESSION['limit_kontakt'] = time();
        $_SESSION['kontakt_sukces'] = 'Wiadomość została wysłana. Dziękujemy za kontakt!';
        header('Location: index.php?idp=kontakt', true, 303);
        exit;
    } catch (Throwable $ex) {
        error_log('Błąd wysyłki SMTP w formularzu kontaktowym: ' . $ex->getMessage());
        $wynik['kodHttp'] = 503;
        $wynik['bladSerwera'] = 'Usługa poczty jest chwilowo niedostępna. Spróbuj ponownie później.';
        return $wynik;
    }
}

/**
 * Obsługuje POST z prośbą o link resetujący hasło administratora.
 * Przy poprawnej walidacji zawsze zwraca 303 i stały komunikat po GET.
 */
function PrzypomnijHaslo(PDO $pdoAuth): array
{
    $wynik = [
        'kodHttp' => 200,
        'email'   => '',
        'blad'    => '',
    ];

    if (!sprawdzCsrf('csrf_reset')) {
        $wynik['kodHttp'] = 403;
        $wynik['blad'] = 'Błąd bezpieczeństwa (brak lub nieprawidłowy token CSRF).';
        return $wynik;
    }

    $ostatniaProba = $_SESSION['limit_reset'] ?? 0;
    if (is_int($ostatniaProba) && (time() - $ostatniaProba) < 30) {
        $wynik['kodHttp'] = 429;
        $wynik['blad'] = 'Zbyt wiele prób. Odczekaj 30 sekund przed kolejną prośbą o reset.';
        return $wynik;
    }

    $emailRaw = $_POST['email'] ?? null;
    if (!is_string($emailRaw)) {
        $wynik['kodHttp'] = 400;
        $wynik['blad'] = 'Nieprawidłowy format adresu e-mail.';
        return $wynik;
    }

    $email = trim($emailRaw);
    $wynik['email'] = $email;

    if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        $wynik['kodHttp'] = 400;
        $wynik['blad'] = 'Podaj poprawny adres e-mail.';
        return $wynik;
    }

    $_SESSION['limit_reset'] = time();

    try {
        $stmt = $pdoAuth->prepare('SELECT id, email FROM admin_accounts WHERE email = :email LIMIT 1');
        $stmt->execute([':email' => $email]);
        $konto = $stmt->fetch();

        if ($konto !== false) {
            $token = bin2hex(random_bytes(32));
            $tokenHash = hash('sha256', $token);

            $stmtUpd = $pdoAuth->prepare(
                'UPDATE admin_accounts
                 SET reset_token_hash = :token_hash,
                     reset_expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 15 MINUTE)
                 WHERE id = :id'
            );
            $stmtUpd->execute([
                ':token_hash' => $tokenHash,
                ':id'         => (int) $konto['id'],
            ]);

            require __DIR__ . '/cfg_mail.php';
            $link = rtrim($appBaseUrl, '/') . '/reset_hasla.php?token=' . urlencode($token);

            $trescMaila = "Otrzymano prośbę o ustawienie nowego hasła do panelu CMS.\n\n"
                . "Aby ustawić nowe hasło, otwórz poniższy jednorazowy link (ważny 15 minut):\n"
                . $link . "\n\n"
                . "Jeśli to nie Ty wysłałeś prośbę, zignoruj tę wiadomość.";

            try {
                WyslijSmtp(
                    (string) $konto['email'],
                    'Reset hasła do panelu CMS',
                    $trescMaila
                );
            } catch (Throwable $smtpEx) {
                error_log('Błąd wysyłki SMTP podczas resetu hasła dla konta ID ' . (int) $konto['id'] . ': ' . $smtpEx->getMessage());
            }
        }
    } catch (Throwable $dbEx) {
        error_log('Błąd bazy podczas prośby o reset hasła: ' . $dbEx->getMessage());
    }

    $_SESSION['reset_flash'] = 'Jeśli adres należy do konta, sprawdź skrzynkę';
    header('Location: reset_hasla.php', true, 303);
    exit;
}