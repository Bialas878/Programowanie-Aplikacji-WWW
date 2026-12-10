<?php
declare(strict_types=1);

$wersjaProjektu = 'v1.7';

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

require_once __DIR__ . '/showpage.php';
require_once __DIR__ . '/contact.php';

$wybranyAlias = null;
$bladKod = 0;
$strona = null;
$menuPozycje = [];
$tytulStrony = 'Sklep sportowy';

$kontaktWynik = [
    'kodHttp'     => 200,
    'wartosci'    => [],
    'bledy'       => [],
    'bladSerwera' => '',
];
$kontaktSukces = $_SESSION['kontakt_sukces'] ?? '';
unset($_SESSION['kontakt_sukces']);
if (!is_string($kontaktSukces)) {
    $kontaktSukces = '';
}

try {
    require_once __DIR__ . '/cfg.php';

    if (!isset($_GET['idp']) || $_GET['idp'] === '') {
        $wybranyAlias = 'glowna';
    } else {
        $idp = $_GET['idp'];
        if (!is_string($idp) || preg_match('/^[a-z0-9-]{1,20}$/', $idp) !== 1) {
            $bladKod = 404;
            http_response_code(404);
            $tytulStrony = '404 - Nie znaleziono podstrony';
        } else {
            $wybranyAlias = $idp;
        }
    }

    if ($bladKod === 0) {
        $strona = PokazPodstrone($pdo, $wybranyAlias);
        if ($strona === null) {
            $bladKod = 404;
            http_response_code(404);
            $tytulStrony = '404 - Nie znaleziono podstrony';
        } else {
            $tytulStrony = $strona['page_title'];
        }
    }

    $stmtMenu = $pdo->query('SELECT alias, page_title FROM page_list WHERE status = 1 ORDER BY id');
    $menuPozycje = $stmtMenu->fetchAll();

    // Obsługa POST formularza kontaktowego na opublikowanej stronie Kontakt
    if ($bladKod === 0 && $wybranyAlias === 'kontakt' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $kontaktWynik = WyslijMailKontakt();
        if ($kontaktWynik['kodHttp'] !== 200) {
            http_response_code($kontaktWynik['kodHttp']);
        }
    }
} catch (Throwable $ex) {
    error_log('Błąd bazy danych w index.php: ' . $ex->getMessage());
    $bladKod = 500;
    http_response_code(500);
    $tytulStrony = '500 - Błąd serwera';
    $menuPozycje = [];
}
?>
<!doctype html>
<html lang="pl">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title><?php echo htmlspecialchars($tytulStrony, ENT_QUOTES, 'UTF-8'); ?></title>
        <link rel="stylesheet" href="css/style.css">
        <script src="vendor/jquery-4.0.0.min.js" defer></script>
        <script src="js/main.js" defer></script>
        <script src="js/lab3.js" defer></script>
    </head>
    <body>
        <section class="narzedzia">
            <nav>
                <?php foreach ($menuPozycje as $pozycja): ?>
                    <?php
                        $aliasMenu = $pozycja['alias'];
                        $href = ($aliasMenu === 'glowna') ? 'index.php' : 'index.php?idp=' . urlencode($aliasMenu);
                        $czyAktywny = ($bladKod === 0 && $wybranyAlias === $aliasMenu);
                    ?>
                    <a href="<?php echo $href; ?>"<?php if ($czyAktywny) echo ' aria-current="page"'; ?>>
                        <?php echo htmlspecialchars($pozycja['page_title'], ENT_QUOTES, 'UTF-8'); ?>
                    </a>
                <?php endforeach; ?>
                <a href="lab4.php">Katalog</a>
                <a href="admin/admin.php">Panel CMS</a>
            </nav>

            <button id="wygladowo" type="button">Zmień kolor na ciemny</button>
            <button id="btn-start" type="button">Start zegara</button>
            <button id="btn-stop" type="button">Stop zegara</button>
        </section>

        <header>
            <h1><?php echo htmlspecialchars($tytulStrony, ENT_QUOTES, 'UTF-8'); ?></h1>
            <p id="wyswietlanie_czasu"></p>
        </header>

        <main>
            <?php if ($bladKod === 404): ?>
                <section>
                    <h2>Nie znaleziono podstrony (404)</h2>
                    <p>Podany adres nie istnieje lub strona jest nieopublikowana.</p>
                    <p><a href="index.php">Powrót na stronę główną</a></p>
                </section>
            <?php elseif ($bladKod === 500): ?>
                <section>
                    <h2>Błąd serwera (500)</h2>
                    <p>Nie udało się połączyć z bazą danych. Spróbuj ponownie później.</p>
                </section>
            <?php else: ?>
                <?php echo $strona['page_content']; ?>
                <?php if ($wybranyAlias === 'kontakt'): ?>
                    <?php
                    PokazKontakt(
                        $kontaktWynik['wartosci'],
                        $kontaktWynik['bledy'],
                        $kontaktSukces,
                        $kontaktWynik['bladSerwera']
                    );
                    ?>
                <?php endif; ?>
            <?php endif; ?>
        </main>

        <footer>
            <p>Wersja projektu: <?php echo htmlspecialchars($wersjaProjektu, ENT_QUOTES, 'UTF-8'); ?></p>
        </footer>
    </body>
</html>