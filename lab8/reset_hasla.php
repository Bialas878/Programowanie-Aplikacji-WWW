<?php
declare(strict_types=1);

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

$czyHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443);

session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'httponly' => true,
    'samesite' => 'Lax',
    'secure'   => $czyHttps,
]);
session_start();

require_once __DIR__ . '/contact.php';

$metoda = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$kodHttp = 200;
$trybWidoku = 'prosba'; // 'prosba' | 'nowe_haslo' | 'blad_krytyczny'
$komunikatBledu = '';
$emailWpisany = '';
$tokenFormularza = '';
$pdoAuth = null;

$flash = $_SESSION['reset_flash'] ?? '';
unset($_SESSION['reset_flash']);
if (!is_string($flash)) {
    $flash = '';
}

try {
    require __DIR__ . '/cfg_auth.php';
} catch (Throwable $ex) {
    error_log('Błąd połączenia PDO w reset_hasla.php: ' . $ex->getMessage());
    $kodHttp = 500;
    $trybWidoku = 'blad_krytyczny';
    $komunikatBledu = 'Błąd połączenia z bazą danych. Spróbuj ponownie później.';
}

if ($kodHttp === 200) {
    if ($metoda === 'POST') {
        $akcja = $_POST['akcja'] ?? '';

        if ($akcja === 'prosba') {
            $wynik = PrzypomnijHaslo($pdoAuth);
            $kodHttp = $wynik['kodHttp'];
            $emailWpisany = $wynik['email'];
            $komunikatBledu = $wynik['blad'];
        } elseif ($akcja === 'zmien_haslo') {
            $trybWidoku = 'nowe_haslo';

            if (!sprawdzCsrf('csrf_reset')) {
                $kodHttp = 403;
                $trybWidoku = 'blad_krytyczny';
                $komunikatBledu = 'Błąd bezpieczeństwa (brak lub nieprawidłowy token CSRF).';
            } else {
                $tokenRaw  = $_POST['token'] ?? null;
                $haslo1Raw = $_POST['haslo'] ?? null;
                $haslo2Raw = $_POST['haslo_powtorz'] ?? null;

                if (!is_string($tokenRaw) || preg_match('/^[0-9a-f]{64}$/', $tokenRaw) !== 1) {
                    $kodHttp = 400;
                    $trybWidoku = 'blad_krytyczny';
                    $komunikatBledu = 'Link resetujący jest nieprawidłowy, zużyty lub wygasł.';
                } elseif (!is_string($haslo1Raw) || !is_string($haslo2Raw)) {
                    $kodHttp = 400;
                    $tokenFormularza = $tokenRaw;
                    $komunikatBledu = 'Nieprawidłowy format danych hasła.';
                } elseif ($haslo1Raw !== $haslo2Raw) {
                    $kodHttp = 400;
                    $tokenFormularza = $tokenRaw;
                    $komunikatBledu = 'Podane hasła nie są identyczne.';
                } elseif (mb_strlen($haslo1Raw, 'UTF-8') < 12) {
                    $kodHttp = 400;
                    $tokenFormularza = $tokenRaw;
                    $komunikatBledu = 'Nowe hasło musi mieć co najmniej 12 znaków.';
                } elseif (strlen($haslo1Raw) > 72) {
                    $kodHttp = 400;
                    $tokenFormularza = $tokenRaw;
                    $komunikatBledu = 'Nowe hasło nie może przekraczać 72 bajtów.';
                } else {
                    try {
                        $tokenHash = hash('sha256', $tokenRaw);
                        $nowyHash  = password_hash($haslo1Raw, PASSWORD_DEFAULT);

                        $stmt = $pdoAuth->prepare(
                            'UPDATE admin_accounts
                             SET password_hash = :password_hash,
                                 reset_token_hash = NULL,
                                 reset_expires_at = NULL,
                                 session_version = session_version + 1
                             WHERE reset_token_hash = :token_hash
                               AND reset_expires_at > UTC_TIMESTAMP()'
                        );
                        $stmt->execute([
                            ':password_hash' => $nowyHash,
                            ':token_hash'    => $tokenHash,
                        ]);

                        if ($stmt->rowCount() === 1) {
                            $_SESSION['admin_flash'] = [
                                'typ'   => 'sukces',
                                'tekst' => 'Hasło zostało zmienione. Zaloguj się nowym hasłem.',
                            ];
                            header('Location: admin/admin.php', true, 303);
                            exit;
                        }

                        $kodHttp = 400;
                        $trybWidoku = 'blad_krytyczny';
                        $komunikatBledu = 'Link resetujący jest nieprawidłowy, zużyty lub wygasł.';
                    } catch (Throwable $ex) {
                        error_log('Błąd zmiany hasła w reset_hasla.php: ' . $ex->getMessage());
                        $kodHttp = 500;
                        $trybWidoku = 'blad_krytyczny';
                        $komunikatBledu = 'Błąd bazy danych podczas zmiany hasła.';
                    }
                }
            }
        } else {
            $kodHttp = 400;
            $trybWidoku = 'blad_krytyczny';
            $komunikatBledu = 'Nieprawidłowa akcja formularza.';
        }
    } elseif ($metoda === 'GET' && isset($_GET['token'])) {
        $tokenGet = $_GET['token'];

        if (!is_string($tokenGet) || preg_match('/^[0-9a-f]{64}$/', $tokenGet) !== 1) {
            $kodHttp = 400;
            $trybWidoku = 'blad_krytyczny';
            $komunikatBledu = 'Link resetujący jest nieprawidłowy, zużyty lub wygasł.';
        } else {
            try {
                $tokenHash = hash('sha256', $tokenGet);
                $stmt = $pdoAuth->prepare(
                    'SELECT id
                     FROM admin_accounts
                     WHERE reset_token_hash = :token_hash
                       AND reset_expires_at > UTC_TIMESTAMP()
                     LIMIT 1'
                );
                $stmt->execute([':token_hash' => $tokenHash]);

                if ($stmt->fetch() === false) {
                    $kodHttp = 400;
                    $trybWidoku = 'blad_krytyczny';
                    $komunikatBledu = 'Link resetujący jest nieprawidłowy, zużyty lub wygasł.';
                } else {
                    $trybWidoku = 'nowe_haslo';
                    $tokenFormularza = $tokenGet;
                }
            } catch (Throwable $ex) {
                error_log('Błąd weryfikacji tokenu w reset_hasla.php: ' . $ex->getMessage());
                $kodHttp = 500;
                $trybWidoku = 'blad_krytyczny';
                $komunikatBledu = 'Błąd bazy danych podczas sprawdzania linku.';
            }
        }
    }
}

$csrf = pobierzCsrf('csrf_reset');
http_response_code($kodHttp);
?>
<!doctype html>
<html lang="pl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Reset hasła administratora – v1.7</title>
    <link rel="stylesheet" href="css/style.css">
</head>
<body>
    <header>
        <h1>Odzyskiwanie dostępu do panelu CMS</h1>
    </header>

    <main>
        <?php if ($flash !== ''): ?>
            <p class="komunikat-sukces" role="status"><?php echo e($flash); ?></p>
        <?php endif; ?>

        <?php if ($trybWidoku === 'blad_krytyczny'): ?>
            <section class="panel-sekcja">
                <p class="komunikat-blad" role="alert"><?php echo e($komunikatBledu); ?></p>
                <p><a href="reset_hasla.php">Poproś o nowy link</a> | <a href="admin/admin.php">Wróć do logowania</a></p>
            </section>
        <?php elseif ($trybWidoku === 'nowe_haslo'): ?>
            <section class="panel-sekcja">
                <h2>Ustaw nowe hasło</h2>
                <?php if ($komunikatBledu !== ''): ?>
                    <p class="komunikat-blad" role="alert"><?php echo e($komunikatBledu); ?></p>
                <?php endif; ?>

                <form method="post" action="reset_hasla.php" class="panel-formularz">
                    <input type="hidden" name="csrf_token" value="<?php echo e($csrf); ?>">
                    <input type="hidden" name="akcja" value="zmien_haslo">
                    <input type="hidden" name="token" value="<?php echo e($tokenFormularza); ?>">

                    <label for="nowe_haslo">Nowe hasło (12 znaków – 72 bajty):</label>
                    <input type="password" id="nowe_haslo" name="haslo" required minlength="12">

                    <label for="powtorz_haslo">Powtórz nowe hasło:</label>
                    <input type="password" id="powtorz_haslo" name="haslo_powtorz" required minlength="12">

                    <button type="submit">Zapisz nowe hasło</button>
                </form>
                <p><a href="admin/admin.php">Anuluj i wróć do logowania</a></p>
            </section>
        <?php else: ?>
            <section class="panel-sekcja">
                <h2>Nie pamiętam hasła</h2>
                <?php if ($komunikatBledu !== ''): ?>
                    <p class="komunikat-blad" role="alert"><?php echo e($komunikatBledu); ?></p>
                <?php endif; ?>

                <form method="post" action="reset_hasla.php" class="panel-formularz">
                    <input type="hidden" name="csrf_token" value="<?php echo e($csrf); ?>">
                    <input type="hidden" name="akcja" value="prosba">

                    <label for="reset_email">Adres e-mail konta administratora:</label>
                    <input type="email" id="reset_email" name="email" required value="<?php echo e($emailWpisany); ?>">

                    <button type="submit">Wyślij link resetujący</button>
                </form>
                <p><a href="admin/admin.php">Wróć do logowania</a> | <a href="index.php">Wróć do sklepu</a></p>
            </section>
        <?php endif; ?>
    </main>

    <footer>
        <p>Panel CMS | Wersja projektu: v1.7</p>
    </footer>
</body>
</html>