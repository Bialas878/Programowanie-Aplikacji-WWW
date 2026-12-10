. Instrukcja uruchomienia i odtworzenia środowiska

Uruchom XAMPP Control Panel i włącz moduły Apache oraz MySQL (port 3307).

Umieść katalog lab7 w folderze C:\xampp\htdocs\lab7\.

Zainstaluj zależności PHP (HTML Purifier) w terminalu w katalogu lab7:

composer install


Odtworzenie bazy danych w http://localhost/phpmyadmin/:

Zaimportuj sql/schema.sql (tworzy bazę moja_strona i tabelę page_list).

Zaimportuj sql/seed.sql (wstawia 4 podstrony opublikowane status = 1 oraz 1 szkic status = 0).

Utworzenie kont SQL w zakładce SQL w phpMyAdmin:

CREATE USER IF NOT EXISTS 'cms_reader'@'localhost' IDENTIFIED BY 'CmsHaslo2026!';
GRANT SELECT ON `moja_strona`.`page_list` TO 'cms_reader'@'localhost';

CREATE USER IF NOT EXISTS 'cms_admin'@'localhost' IDENTIFIED BY 'AdminBaza2026!';
GRANT SELECT, INSERT, UPDATE, DELETE ON `moja_strona`.`page_list` TO 'cms_admin'@'localhost';
FLUSH PRIVILEGES;


Konfiguracja lokalna (pliki wykluczone z Git przez .gitignore):

Skopiuj cfg.example.php jako cfg.php i uzupełnij hasło dla cms_reader.

Wygeneruj skrót hasła administratora w terminalu:

php -r "echo password_hash('TwojeHaslo', PASSWORD_DEFAULT) . PHP_EOL;"


Skopiuj admin/cfg_admin.example.php jako admin/cfg_admin.php, wpisz login, wygenerowany hash hasła oraz hasło do konta cms_admin.

Otwórz aplikację w przeglądarce:

Sklep publiczny: http://localhost/lab7/index.php

Panel administratora: http://localhost/lab7/admin/admin.php

2. Pseudokod obsługi zapisu i sprawdzania uprawnień

1. Uruchom sesję (HttpOnly, SameSite=Lax) przed wysłaniem HTML.
2. Odczytaj metodę żądania i akcję z dozwolonej stałej listy.
3. Jeśli metoda == POST:
   a) [UPRAWNIENIA - CSRF]: Porównaj token z POST z $_SESSION['csrf_admin'] przez hash_equals().
      Brak lub błąd -> HTTP 403, zakończ bez zmian w bazie.
   b) Jeśli akcja == 'loguj':
      Zweryfikuj login i hasło przez password_verify().
      Błąd -> pokaż formularz z komunikatem.
      Sukces -> session_regenerate_id(true), ustaw $_SESSION['admin_zalogowany'] = true,
               odśwież token CSRF, przekieruj 303 + exit.
   c) [UPRAWNIENIA - SESJA]: Dla pozostałych akcji POST (wyloguj, dodaj, edytuj, usun):
      Jeśli $_SESSION['admin_zalogowany'] !== true -> HTTP 403, zakończ bez zmian.
   d) Jeśli akcja == 'wyloguj':
      Usuń flagę panelu i token CSRF (zachowaj wybór produktu z lab4.php), przekieruj 303 + exit.
   e) Dla akcji zapisu/usunięcia:
      - Zwaliduj typy/zakresy (id, alias, tytuł, status) i oczyść HTML przez HTML Purifier -> błąd: HTTP 400.
      - Próba usunięcia/wyłączenia 'glowna' lub duplikat aliasu -> HTTP 409.
      - Brak rekordu -> HTTP 404.
      - Wykonaj prepare() i execute() (INSERT / UPDATE ... WHERE id = :id / DELETE ... WHERE id = :id).
      - Awaria bazy -> log do error_log(), HTTP 500 bez szczegółów technicznych.
      - Sukces -> przekierowanie 303 + exit.
4. Jeśli metoda == GET:
   a) [UPRAWNIENIA - WIDOK]: Jeśli brak sesji admina -> pokaż tylko FormularzLogowania().
   b) W przeciwnym razie wyświetl wybrany widok (lista, dodaj, edytuj, usun).


3. Wyniki prób testowych

Test 1 – Dostęp do panelu: Bez logowania widać tylko formularz; bezpośredni POST na dodanie, edycję lub usunięcie zwraca 403, baza bez zmian. Wynik: OK.

Test 2 – Logowanie i sesja: Błędne hasło ponownie pokazuje formularz bez flagi. Poprawne logowanie zmienia ID sesji i otwiera panel. Po wylogowaniu zapis jest zablokowany, a wybór z lab4.php pozostaje w sesji. Wynik: OK.

Test 3 – Dodanie i publikacja: Dodanie szkicu (status=0) nie zmienia menu ani widoku publicznego; publikacja (status=1) od razu aktualizuje menu i stronę. Powtórzony alias daje 409 bez utworzenia rekordu. Wynik: OK.

Test 4 – Edycja i odświeżenie: Zmiana tytułu i treści zachowuje id i alias. W Network widać POST 303, potem GET 200; F5 nie ponawia operacji. Zapis bez zmian kończy się sukcesem. Wynik: OK.

Test 5 – Usuwanie i strona główna: GET i Anuluj nie usuwają rekordu; potwierdzony POST usuwa tylko wskazany rekord. Próba usunięcia lub wyłączenia glowna daje 409, inne strony działają. Wynik: OK.

Test 6 – Walidacja i token CSRF: Pusty tytuł, id=0, tablica zamiast id i błędny alias dają 400. Nieistniejące id daje 404. Brak lub zmiana tokenu CSRF daje 403 bez zmian w bazie. Wynik: OK.

Test 7 – Treść HTML i stare funkcje: Wstawienie <script>, onclick i </textarea> nie uruchamia kodu w panelu ani w sklepie. Polskie znaki, 3 filmy, AJAX (status.php) i katalog (lab4.php) działają poprawnie. Wynik: OK.
