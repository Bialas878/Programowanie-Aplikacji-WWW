<?php
declare(strict_types=1);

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

require_once __DIR__ . '/../vendor/autoload.php';

function e(string $tekst): string
{
    return htmlspecialchars($tekst, ENT_QUOTES, 'UTF-8');
}

function pobierzTokenCsrf(): string
{
    if (empty($_SESSION['csrf_admin']) || !is_string($_SESSION['csrf_admin'])) {
        $_SESSION['csrf_admin'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_admin'];
}

function sprawdzTokenCsrf(): bool
{
    $tokenSesja = $_SESSION['csrf_admin'] ?? null;
    $tokenPost  = $_POST['csrf_token'] ?? null;

    return is_string($tokenSesja)
        && is_string($tokenPost)
        && $tokenSesja !== ''
        && hash_equals($tokenSesja, $tokenPost);
}

function wyczyscSesjePanelu(): void
{
    unset(
        $_SESSION['admin_zalogowany'],
        $_SESSION['admin_id'],
        $_SESSION['admin_session_version'],
        $_SESSION['csrf_admin']
    );
}

function czyAdminZalogowany(): bool
{
    return isset($_SESSION['admin_zalogowany'], $_SESSION['admin_id'], $_SESSION['admin_session_version'])
        && $_SESSION['admin_zalogowany'] === true
        && is_int($_SESSION['admin_id'])
        && is_int($_SESSION['admin_session_version']);
}

/**
 * Sprawdza aktualną wartość session_version w admin_accounts.
 * W razie braku konta lub zmiany wersji usuwa wyłącznie stan logowania panelu.
 */
function zweryfikujWersjeSesji(PDO $pdoAuth): bool
{
    if (!czyAdminZalogowany()) {
        return false;
    }

    $stmt = $pdoAuth->prepare('SELECT session_version FROM admin_accounts WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $_SESSION['admin_id']]);
    $wiersz = $stmt->fetch();

    if ($wiersz === false || (int) $wiersz['session_version'] !== $_SESSION['admin_session_version']) {
        wyczyscSesjePanelu();
        return false;
    }

    return true;
}

function przekierujZKomunikatem(string $url, string $typ, string $tekst): never
{
    $_SESSION['admin_flash'] = ['typ' => $typ, 'tekst' => $tekst];
    header('Location: ' . $url, true, 303);
    exit;
}

function utworzPurifier(): HTMLPurifier
{
    $config = HTMLPurifier_Config::createDefault();
    $config->set('Core.Encoding', 'UTF-8');
    $config->set('Cache.DefinitionImpl', null);
    $config->set('Attr.EnableID', true);
    $config->set('Attr.AllowedFrameTargets', ['_blank']);
    $config->set('Attr.AllowedRel', ['noopener', 'noreferrer']);
    $config->set('HTML.SafeIframe', true);
    $config->set(
        'URI.SafeIframeRegexp',
        '%^(https?:)?//(www\.youtube\.com/embed/|www\.youtube-nocookie\.com/embed/)%'
    );

    $config->set(
        'HTML.Allowed',
        'section[class|id],article[class|id],h2[class|id],h3[class|id],p[class|id|role],' .
        'strong,em,b,i,u,br,ul[class|id],ol[class|id],li[class|id],' .
        'a[href|title|target|rel|class|id],img[src|alt|width|height|class|id],' .
        'table[class|id],caption,thead,tbody,tr,th[scope|class|id],td[class|id],' .
        'span[class|id],div[class|id],' .
        'form[method|action|class|id],label[for|class|id],' .
        'input[type|name|id|value|required|min|max|step|class],' .
        'select[id|name|required|class],option[value|selected],' .
        'textarea[name|id|required|minlength|maxlength|class],' .
        'button[type|class|id|aria-pressed],' .
        'iframe[src|title|width|height|loading|allow|referrerpolicy|allowfullscreen|class|id]'
    );

    $config->set('HTML.DefinitionID', 'cms-lab7-html5');
    $config->set('HTML.DefinitionRev', 1);
    if ($def = $config->maybeGetRawHTMLDefinition()) {
        $def->addElement('section', 'Block', 'Flow', 'Common');
        $def->addElement('article', 'Block', 'Flow', 'Common');
        $def->addElement('button', 'Inline', 'Inline', 'Common', [
            'type' => 'Enum#button,submit,reset',
            'aria-pressed' => 'Enum#true,false',
        ]);
        $def->addElement('form', 'Block', 'Flow', 'Common', [
            'action' => 'URI',
            'method' => 'Enum#get,post',
        ]);
        $def->addElement('label', 'Inline', 'Inline', 'Common', ['for' => 'Text']);
        $def->addElement('input', 'Inline', 'Empty', 'Common', [
            'type' => 'Enum#text,hidden,email,number,search,password',
            'name' => 'Text',
            'value' => 'Text',
            'required' => 'Bool#required',
            'min' => 'Text',
            'max' => 'Text',
            'step' => 'Text',
        ]);
        $def->addElement('select', 'Inline', 'Optional: option', 'Common', [
            'name' => 'Text',
            'required' => 'Bool#required',
        ]);
        $def->addElement('option', 'Inline', 'Inline', 'Common', [
            'value' => 'Text',
            'selected' => 'Bool#selected',
        ]);
        $def->addElement('textarea', 'Inline', '#PCDATA', 'Common', [
            'name' => 'Text',
            'required' => 'Bool#required',
            'minlength' => 'Number',
            'maxlength' => 'Number',
        ]);
        $def->addAttribute('p', 'role', 'Text');
        $def->addAttribute('iframe', 'loading', 'Enum#lazy,eager');
        $def->addAttribute('iframe', 'allow', 'Text');
        $def->addAttribute('iframe', 'referrerpolicy', 'Text');
        $def->addAttribute('iframe', 'allowfullscreen', 'Bool#allowfullscreen');
    }

    return new HTMLPurifier($config);
}

function walidujId(mixed $suroweId): ?int
{
    if (!is_string($suroweId) && !is_int($suroweId)) {
        return null;
    }
    $id = filter_var((string) $suroweId, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1],
    ]);
    return $id === false ? null : (int) $id;
}

function walidujDaneStrony(array $post, bool $wymagajAliasu, HTMLPurifier $purifier): array
{
    $bledy = [];
    $dane  = ['alias' => '', 'page_title' => '', 'page_content' => '', 'status' => 0];

    if ($wymagajAliasu) {
        $alias = $post['alias'] ?? null;
        if (!is_string($alias)) {
            $bledy[] = 'Nieprawidłowy typ aliasu.';
        } else {
            $alias = trim($alias);
            if (!preg_match('/^[a-z0-9-]{1,20}$/', $alias)) {
                $bledy[] = 'Alias musi mieć 1–20 znaków (małe litery a-z, cyfry lub łącznik).';
            }
            $dane['alias'] = $alias;
        }
    }

    $tytul = $post['page_title'] ?? null;
    if (!is_string($tytul)) {
        $bledy[] = 'Nieprawidłowy typ tytułu.';
    } else {
        $tytul = trim($tytul);
        $dlugoscTytulu = mb_strlen($tytul, 'UTF-8');
        if ($dlugoscTytulu < 1 || $dlugoscTytulu > 255) {
            $bledy[] = 'Tytuł musi mieć od 1 do 255 znaków.';
        }
        $dane['page_title'] = $tytul;
    }

    $tresc = $post['page_content'] ?? null;
    if (!is_string($tresc)) {
        $bledy[] = 'Nieprawidłowy typ treści HTML.';
    } else {
        $oczyszczona = trim($purifier->purify($tresc));
        if ($oczyszczona === '') {
            $bledy[] = 'Treść po oczyszczeniu HTML nie może być pusta.';
        } elseif (strlen($oczyszczona) > 60000) {
            $bledy[] = 'Treść po oczyszczeniu przekracza 60 000 bajtów UTF-8.';
        }
        $dane['page_content'] = $oczyszczona;
    }

    if (!array_key_exists('status', $post)) {
        $dane['status'] = 0;
    } elseif ($post['status'] === '1') {
        $dane['status'] = 1;
    } else {
        $bledy[] = 'Nieprawidłowa wartość pola publikacji.';
    }

    return ['bledy' => $bledy, 'dane' => $dane];
}

// =========================================================================
// WIDOKI PANELU
// =========================================================================

function FormularzLogowania(string $blad = '', string $loginWartosc = ''): void
{
    $csrf = pobierzTokenCsrf();
    ?>
    <section class="panel-sekcja">
        <h2>Logowanie do panelu CMS</h2>
        <?php if ($blad !== ''): ?>
            <p class="komunikat-blad" role="alert"><?php echo e($blad); ?></p>
        <?php endif; ?>
        <form method="post" action="admin.php" class="panel-formularz">
            <input type="hidden" name="csrf_token" value="<?php echo e($csrf); ?>">
            <input type="hidden" name="akcja" value="loguj">

            <label for="admin_login">Login administratora:</label>
            <input type="text" id="admin_login" name="login" required value="<?php echo e($loginWartosc); ?>">

            <label for="admin_haslo">Hasło:</label>
            <input type="password" id="admin_haslo" name="haslo" required>

            <button type="submit">Zaloguj się</button>
        </form>
        <p><a href="../reset_hasla.php">Nie pamiętam hasła</a></p>
    </section>
    <?php
}

function ListaPodstron(PDO $pdo): void
{
    $csrf = pobierzTokenCsrf();
    $stmt = $pdo->query('SELECT id, alias, page_title, status FROM page_list ORDER BY id ASC');
    ?>
    <section class="panel-sekcja">
        <div class="panel-pasek-akcji">
            <a class="przycisk-link" href="admin.php?akcja=dodaj">Nowa podstrona</a>
            <a class="przycisk-link" href="../index.php">Wróć do sklepu</a>
            <form method="post" action="admin.php" class="formularz-inline">
                <input type="hidden" name="csrf_token" value="<?php echo e($csrf); ?>">
                <input type="hidden" name="akcja" value="wyloguj">
                <button type="submit">Wyloguj</button>
            </form>
        </div>

        <h2>Lista podstron</h2>
        <table class="panel-tabela">
            <thead>
                <tr>
                    <th scope="col">ID</th>
                    <th scope="col">Alias</th>
                    <th scope="col">Tytuł</th>
                    <th scope="col">Status</th>
                    <th scope="col">Akcje</th>
                </tr>
            </thead>
            <tbody>
                <?php while ($wiersz = $stmt->fetch()): ?>
                    <tr>
                        <td><?php echo (int) $wiersz['id']; ?></td>
                        <td><?php echo e((string) $wiersz['alias']); ?></td>
                        <td><?php echo e((string) $wiersz['page_title']); ?></td>
                        <td><?php echo ((int) $wiersz['status'] === 1) ? 'Opublikowana (1)' : 'Szkic (0)'; ?></td>
                        <td>
                            <a href="admin.php?akcja=edytuj&amp;id=<?php echo (int) $wiersz['id']; ?>">Edytuj</a>
                            <?php if ($wiersz['alias'] !== 'glowna'): ?>
                                | <a href="admin.php?akcja=usun&amp;id=<?php echo (int) $wiersz['id']; ?>">Usuń</a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endwhile; ?>
            </tbody>
        </table>
    </section>
    <?php
}

function FormularzWspolnyPodstrony(
    string $akcja,
    string $tytulNaglowka,
    array $wartosci,
    array $bledy,
    bool $czyEdycja
): void {
    $csrf = pobierzTokenCsrf();
    ?>
    <section class="panel-sekcja">
        <p><a href="admin.php">Wróć do listy podstron</a></p>
        <h2><?php echo e($tytulNaglowka); ?></h2>

        <?php if (!empty($bledy)): ?>
            <ul class="komunikat-blad" role="alert">
                <?php foreach ($bledy as $blad): ?>
                    <li><?php echo e($blad); ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <form method="post" action="admin.php" class="panel-formularz">
            <input type="hidden" name="csrf_token" value="<?php echo e($csrf); ?>">
            <input type="hidden" name="akcja" value="<?php echo e($akcja); ?>">
            <?php if ($czyEdycja): ?>
                <input type="hidden" name="id" value="<?php echo (int) $wartosci['id']; ?>">
                <p><strong>Alias (stały):</strong> <?php echo e((string) $wartosci['alias']); ?></p>
            <?php else: ?>
                <label for="pole_alias">Alias (1–20 małych liter, cyfr lub „-”):</label>
                <input
                    type="text"
                    id="pole_alias"
                    name="alias"
                    required
                    maxlength="20"
                    pattern="[a-z0-9-]{1,20}"
                    value="<?php echo e((string) $wartosci['alias']); ?>"
                >
            <?php endif; ?>

            <label for="pole_tytul">Tytuł strony (1–255 znaków):</label>
            <input
                type="text"
                id="pole_tytul"
                name="page_title"
                required
                maxlength="255"
                value="<?php echo e((string) $wartosci['page_title']); ?>"
            >

            <label for="pole_tresc">Treść HTML:</label>
            <textarea id="pole_tresc" name="page_content" rows="12" required><?php echo e((string) $wartosci['page_content']); ?></textarea>

            <label class="checkbox-etykieta" for="pole_status">
                <input
                    type="checkbox"
                    id="pole_status"
                    name="status"
                    value="1"
                    <?php if ((int) $wartosci['status'] === 1) echo 'checked'; ?>
                >
                Opublikowana w sklepie (status = 1)
            </label>

            <button type="submit"><?php echo $czyEdycja ? 'Zapisz zmiany' : 'Dodaj podstronę'; ?></button>
        </form>
    </section>
    <?php
}

function EdytujPodstrone(PDO $pdo, int $id, ?array $nadpisaneDane = null, array $bledy = []): int
{
    $stmt = $pdo->prepare('SELECT id, alias, page_title, page_content, status FROM page_list WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $id]);
    $rekord = $stmt->fetch();

    if ($rekord === false) {
        return 404;
    }

    $wartosci = [
        'id'           => (int) $rekord['id'],
        'alias'        => (string) $rekord['alias'],
        'page_title'   => $nadpisaneDane['page_title'] ?? (string) $rekord['page_title'],
        'page_content' => $nadpisaneDane['page_content'] ?? (string) $rekord['page_content'],
        'status'       => $nadpisaneDane['status'] ?? (int) $rekord['status'],
    ];

    FormularzWspolnyPodstrony('edytuj', 'Edycja podstrony #' . $wartosci['id'], $wartosci, $bledy, true);
    return 200;
}

function DodajNowaPodstrone(?array $nadpisaneDane = null, array $bledy = []): void
{
    $wartosci = [
        'alias'        => $nadpisaneDane['alias'] ?? '',
        'page_title'   => $nadpisaneDane['page_title'] ?? '',
        'page_content' => $nadpisaneDane['page_content'] ?? '',
        'status'       => $nadpisaneDane['status'] ?? 0,
    ];

    FormularzWspolnyPodstrony('dodaj', 'Dodawanie nowej podstrony', $wartosci, $bledy, false);
}

function UsunPodstrone(PDO $pdo, int $id): int
{
    $stmt = $pdo->prepare('SELECT id, alias, page_title FROM page_list WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $id]);
    $rekord = $stmt->fetch();

    if ($rekord === false) {
        return 404;
    }

    $csrf = pobierzTokenCsrf();
    ?>
    <section class="panel-sekcja">
        <h2>Potwierdzenie usunięcia</h2>
        <p>Czy na pewno chcesz usunąć podstronę <strong>#<?php echo (int) $rekord['id']; ?> – <?php echo e((string) $rekord['page_title']); ?></strong> (alias: <code><?php echo e((string) $rekord['alias']); ?></code>)?</p>

        <form method="post" action="admin.php" class="panel-formularz">
            <input type="hidden" name="csrf_token" value="<?php echo e($csrf); ?>">
            <input type="hidden" name="akcja" value="usun">
            <input type="hidden" name="id" value="<?php echo (int) $rekord['id']; ?>">
            <button type="submit">Potwierdź usunięcie</button>
            <a class="przycisk-link" href="admin.php">Anuluj</a>
        </form>
    </section>
    <?php
    return 200;
}

// =========================================================================
// OBSŁUGA ŻĄDANIA PRZED WYSŁANIEM HTML
// =========================================================================

$dozwoloneAkcjeGet  = ['lista', 'dodaj', 'edytuj', 'usun'];
$dozwoloneAkcjePost = ['loguj', 'wyloguj', 'dodaj', 'edytuj', 'usun'];

$metoda = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$kodHttp = 200;
$bladKrytyczny = '';
$bladLogowania = '';
$loginWpisany = '';
$widok = 'lista';
$idWidoku = null;
$bledyFormularza = [];
$daneFormularza = null;
$pdoAdmin = null;
$pdoAuth  = null;
$zalogowany = false;

$flash = $_SESSION['admin_flash'] ?? null;
unset($_SESSION['admin_flash']);

try {
    require __DIR__ . '/cfg_admin.php';
    require __DIR__ . '/../cfg_auth.php';
} catch (Throwable $ex) {
    error_log('Błąd połączenia PDO w panelu admina: ' . $ex->getMessage());
    $kodHttp = 500;
    $bladKrytyczny = 'Błąd połączenia z bazą danych. Spróbuj ponownie później.';
}

if ($kodHttp === 200) {
    try {
        $zalogowany = zweryfikujWersjeSesji($pdoAuth);
    } catch (Throwable $ex) {
        error_log('Błąd weryfikacji sesji w admin_accounts: ' . $ex->getMessage());
        $kodHttp = 500;
        $bladKrytyczny = 'Błąd połączenia z bazą danych. Spróbuj ponownie później.';
    }
}

if ($kodHttp === 200) {
    if ($metoda === 'POST') {
        $akcjaPost = $_POST['akcja'] ?? null;

        if (!is_string($akcjaPost) || !in_array($akcjaPost, $dozwoloneAkcjePost, true)) {
            $kodHttp = 400;
            $bledyFormularza[] = 'Nieznana akcja formularza.';
        } elseif (!sprawdzTokenCsrf()) {
            $kodHttp = 403;
            $bladKrytyczny = 'Błąd bezpieczeństwa (brak lub nieprawidłowy token CSRF).';
        } elseif ($akcjaPost === 'loguj') {
            $loginRaw = $_POST['login'] ?? null;
            $hasloRaw = $_POST['haslo'] ?? null;

            if (!is_string($loginRaw) || !is_string($hasloRaw)) {
                $kodHttp = 400;
                $bladLogowania = 'Nieprawidłowy format danych logowania.';
            } else {
                $loginWpisany = trim($loginRaw);
                if ($loginWpisany === '' || $hasloRaw === '') {
                    $kodHttp = 400;
                    $bladLogowania = 'Nieprawidłowy login lub hasło.';
                } else {
                    try {
                        $stmtKonto = $pdoAuth->prepare(
                            'SELECT id, login, password_hash, session_version
                             FROM admin_accounts
                             WHERE login = :login
                             LIMIT 1'
                        );
                        $stmtKonto->execute([':login' => $loginWpisany]);
                        $konto = $stmtKonto->fetch();

                        if ($konto !== false && password_verify($hasloRaw, (string) $konto['password_hash'])) {
                            session_regenerate_id(true);
                            $_SESSION['admin_zalogowany']      = true;
                            $_SESSION['admin_id']              = (int) $konto['id'];
                            $_SESSION['admin_session_version'] = (int) $konto['session_version'];
                            $_SESSION['csrf_admin']            = bin2hex(random_bytes(32));
                            przekierujZKomunikatem('admin.php', 'sukces', 'Zalogowano pomyślnie.');
                        } else {
                            $bladLogowania = 'Nieprawidłowy login lub hasło.';
                        }
                    } catch (Throwable $ex) {
                        error_log('Błąd logowania z admin_accounts: ' . $ex->getMessage());
                        $kodHttp = 500;
                        $bladKrytyczny = 'Błąd bazy danych podczas logowania.';
                    }
                }
            }
        } elseif (!$zalogowany) {
            $kodHttp = 403;
            $bladKrytyczny = 'Brak dostępu lub sesja wygasła. Zaloguj się ponownie do panelu administratora.';
        } elseif ($akcjaPost === 'wyloguj') {
            wyczyscSesjePanelu();
            przekierujZKomunikatem('admin.php', 'sukces', 'Wylogowano z panelu.');
        } else {
            try {
                if ($akcjaPost === 'dodaj') {
                    $purifier = utworzPurifier();
                    $wynikWalidacji = walidujDaneStrony($_POST, true, $purifier);
                    $bledyFormularza = $wynikWalidacji['bledy'];
                    $daneFormularza  = $wynikWalidacji['dane'];
                    $widok = 'dodaj';

                    if (empty($bledyFormularza)) {
                        $stmt = $pdoAdmin->prepare(
                            'INSERT INTO page_list (alias, page_title, page_content, status)
                             VALUES (:alias, :title, :content, :status)'
                        );
                        $stmt->execute([
                            ':alias'   => $daneFormularza['alias'],
                            ':title'   => $daneFormularza['page_title'],
                            ':content' => $daneFormularza['page_content'],
                            ':status'  => $daneFormularza['status'],
                        ]);
                        przekierujZKomunikatem('admin.php', 'sukces', 'Dodano nową podstronę.');
                    } else {
                        $kodHttp = 400;
                    }
                } elseif ($akcjaPost === 'edytuj') {
                    $id = walidujId($_POST['id'] ?? null);
                    $widok = 'edytuj';
                    $idWidoku = $id;

                    if ($id === null) {
                        $kodHttp = 400;
                        $bladKrytyczny = 'Nieprawidłowe id podstrony.';
                    } else {
                        $stmtCheck = $pdoAdmin->prepare('SELECT id, alias FROM page_list WHERE id = :id LIMIT 1');
                        $stmtCheck->execute([':id' => $id]);
                        $istniejacy = $stmtCheck->fetch();

                        if ($istniejacy === false) {
                            $kodHttp = 404;
                            $bladKrytyczny = 'Nie znaleziono podstrony o podanym id.';
                        } else {
                            $purifier = utworzPurifier();
                            $wynikWalidacji = walidujDaneStrony($_POST, false, $purifier);
                            $bledyFormularza = $wynikWalidacji['bledy'];
                            $daneFormularza  = $wynikWalidacji['dane'];

                            if (!empty($bledyFormularza)) {
                                $kodHttp = 400;
                            } elseif ($istniejacy['alias'] === 'glowna' && $daneFormularza['status'] === 0) {
                                $kodHttp = 409;
                                $bledyFormularza[] = 'Strony głównej (glowna) nie wolno wyłączać.';
                            } else {
                                $stmt = $pdoAdmin->prepare(
                                    'UPDATE page_list
                                     SET page_title = :title, page_content = :content, status = :status
                                     WHERE id = :id'
                                );
                                $stmt->execute([
                                    ':title'   => $daneFormularza['page_title'],
                                    ':content' => $daneFormularza['page_content'],
                                    ':status'  => $daneFormularza['status'],
                                    ':id'      => $id,
                                ]);
                                przekierujZKomunikatem('admin.php', 'sukces', 'Zapisano zmiany w podstronie #' . $id . '.');
                            }
                        }
                    }
                } elseif ($akcjaPost === 'usun') {
                    $id = walidujId($_POST['id'] ?? null);
                    if ($id === null) {
                        $kodHttp = 400;
                        $bladKrytyczny = 'Nieprawidłowe id podstrony.';
                    } else {
                        $stmtCheck = $pdoAdmin->prepare('SELECT id, alias FROM page_list WHERE id = :id LIMIT 1');
                        $stmtCheck->execute([':id' => $id]);
                        $istniejacy = $stmtCheck->fetch();

                        if ($istniejacy === false) {
                            $kodHttp = 404;
                            $bladKrytyczny = 'Nie znaleziono podstrony do usunięcia.';
                        } elseif ($istniejacy['alias'] === 'glowna') {
                            $kodHttp = 409;
                            $bladKrytyczny = 'Strony głównej (glowna) nie wolno usuwać.';
                        } else {
                            $stmt = $pdoAdmin->prepare('DELETE FROM page_list WHERE id = :id');
                            $stmt->execute([':id' => $id]);
                            przekierujZKomunikatem('admin.php', 'sukces', 'Usunięto podstronę #' . $id . '.');
                        }
                    }
                }
            } catch (PDOException $ex) {
                if ($ex->getCode() === '23000') {
                    $kodHttp = 409;
                    $bledyFormularza[] = 'Podany alias już istnieje w bazie danych.';
                } else {
                    error_log('Błąd SQL w panelu admina: ' . $ex->getMessage());
                    $kodHttp = 500;
                    $bladKrytyczny = 'Błąd bazy danych podczas zapisu. Spróbuj ponownie później.';
                }
            }
        }
    } elseif ($metoda === 'GET' && $zalogowany) {
        $akcjaGet = $_GET['akcja'] ?? 'lista';
        if (!is_string($akcjaGet) || !in_array($akcjaGet, $dozwoloneAkcjeGet, true)) {
            $kodHttp = 400;
            $bladKrytyczny = 'Nieprawidłowa akcja.';
        } else {
            $widok = $akcjaGet;
            if ($widok === 'edytuj' || $widok === 'usun') {
                $idWidoku = walidujId($_GET['id'] ?? null);
                if ($idWidoku === null) {
                    $kodHttp = 400;
                    $bladKrytyczny = 'Nieprawidłowe id podstrony.';
                }
            }
        }
    }
}

http_response_code($kodHttp);
?>
<!doctype html>
<html lang="pl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Panel CMS – v1.7</title>
    <link rel="stylesheet" href="../css/style.css">
</head>
<body>
    <header>
        <h1>Panel administratora CMS</h1>
    </header>

    <main>
        <?php if (is_array($flash) && isset($flash['tekst'])): ?>
            <p class="komunikat-sukces" role="status"><?php echo e((string) $flash['tekst']); ?></p>
        <?php endif; ?>

        <?php if ($bladKrytyczny !== ''): ?>
            <section class="panel-sekcja">
                <p class="komunikat-blad" role="alert"><?php echo e($bladKrytyczny); ?></p>
                <p><a href="admin.php">Wróć do panelu</a> | <a href="../index.php">Wróć do sklepu</a></p>
            </section>
        <?php elseif (!$zalogowany): ?>
            <?php FormularzLogowania($bladLogowania, $loginWpisany); ?>
            <p><a href="../index.php">Wróć do sklepu</a></p>
        <?php else: ?>
            <?php
            try {
                if ($widok === 'dodaj') {
                    DodajNowaPodstrone($daneFormularza, $bledyFormularza);
                } elseif ($widok === 'edytuj' && $idWidoku !== null) {
                    $statusEdycji = EdytujPodstrone($pdoAdmin, $idWidoku, $daneFormularza, $bledyFormularza);
                    if ($statusEdycji === 404) {
                        echo '<p class="komunikat-blad" role="alert">Nie znaleziono podstrony (404).</p>';
                        echo '<p><a href="admin.php">Wróć do listy</a></p>';
                    }
                } elseif ($widok === 'usun' && $idWidoku !== null) {
                    $statusUsun = UsunPodstrone($pdoAdmin, $idWidoku);
                    if ($statusUsun === 404) {
                        echo '<p class="komunikat-blad" role="alert">Nie znaleziono podstrony (404).</p>';
                        echo '<p><a href="admin.php">Wróć do listy</a></p>';
                    }
                } else {
                    ListaPodstron($pdoAdmin);
                }
            } catch (PDOException $ex) {
                error_log('Błąd odczytu w panelu admina: ' . $ex->getMessage());
                echo '<p class="komunikat-blad" role="alert">Błąd bazy danych podczas odczytu.</p>';
            }
            ?>
        <?php endif; ?>
    </main>

    <footer>
        <p>Panel CMS | Wersja projektu: v1.7</p>
    </footer>
</body>
</html>