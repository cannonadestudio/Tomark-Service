=== AeroHangar ===
Contributors: Cannonade Łukasz Bełdowski
Requires at least: 6.2
Requires PHP: 8.1
Stable tag: 1.30.1
License: GPLv2 or later

Serwer aplikacji AeroHangar w WordPressie + konta pilotów (Konto Cannonade: jeden klucz dla AeroHangar i Pilot Logbook) + sprzedaż dostępu przez WooCommerce.

== Instalacja ==
1. Wtyczki → Dodaj nową → Wyślij wtyczkę na serwer → aerohangar.zip → Włącz.
2. AeroHangar → Import ze starego serwera: adres starego serwera (np. https://horyzontbezgranic.pl/aerohangar/public) i – opcjonalnie – pliki z jego folderu private/state (wpisy ukryte, instalacje, zapytania).
3. AeroHangar → Informacje: skopiuj fragment do data/config.json w GitHubie (dataBaseUrl + apiUrl) i sekrety AH_SERVER / AH_CRON_KEY. Od tej chwili aplikacje i automat korzystają z WordPressa.
4. Utwórz stronę „Konto” z kodem [cannonade_konto] (albo korzystaj z WooCommerce → Moje konto → AeroHangar).

== Panel ==
AeroHangar → Otwórz panel: biuletyny, typy, kontakty (serwisy, producenci, dealerzy, mechanicy, instruktorzy, szkoły, egzaminatorzy, lekarze orzecznicy, centra medyczne), partnerzy, zapytania serwisowe, sponsor, zgłoszenia, statystyki, instalacje i Pro, konta pilotów, historia i kopie, ustawienia.
Uprawnienia: administrator – wszystko; redaktor – edycja danych.

== Konta pilotów ==
Pilot loguje się do WordPressa, tworzy klucz (CNA-…) i wkleja go w AeroHangar (O aplikacji → Konto) oraz w Pilot Logbook. Klucz jest zapisany tylko jako skrót (HMAC), widać go raz.
Na koncie: kopia danych aplikacji (samoloty, wpisy, biuletyny), Pro dla wszystkich telefonów pilota.
Dla innych wtyczek (Pilot Logbook): cannonade_user_from_request(), filtry cannonade_account_apps, cannonade_logbook_hours, cannonade_user_from_key.

== WooCommerce ==
Produkt → sekcja „AeroHangar”: „Daje dostęp AeroHangar”, plan (pilot / mechanik / aeroklub), czas w dniach (0 = bez limitu).
Opłacone zamówienie → dostęp na koncie kupującego (kolejne zakupy przedłużają). Zwrot / anulowanie → dostęp z tego zamówienia odebrany. Obsługa WooCommerce Subscriptions. Zakup wymaga konta.
UWAGA (Google Play): w aplikacji z Google Play nie umieszczaj linków ani przycisków prowadzących do zakupu na stronie – Google wymaga wtedy płatności przez Google Play. Dostęp kupiony na stronie (np. przez mechaników, aerokluby) może działać w aplikacji.

== Dane ==
Publiczne: wp-content/uploads/aerohangar/data/*.json. Prywatne: tabela {prefix}aerohangar_store w bazie WordPressa (kopia bazy = kopia wszystkiego).

== Changelog ==
= 1.30.1 =
* Kokpit: przy przechodzeniu między stronami AeroHangar nie miga już okienko logowania (zamiast niego krótko „Wczytywanie…”).

= 1.30.0 =
* Panel w kokpicie WordPressa wygląda jak część WordPressa: tytuł strony, białe pola z szarą ramką, niebieskie przyciski, jedna przewijana strona (bez drugiego paska przewijania).
* Bez ponownego logowania: wygasły kod bezpieczeństwa odświeża się sam; logowanie, gdy naprawdę potrzebne, otwiera się na całej stronie, nie w ramce.
* Menu AeroHangar → Wszystkie samoloty (administrator).

= 1.29.0 =
* „Wszystkie samoloty”: grupowanie według kategorii (UL / EASA), producenta, typu, rodzaju konta albo właściciela; liczba samolotów i łączny nalot w każdej grupie.

= 1.28.0 =
* Zaplecze → Konta → „Wszystkie samoloty” (tylko administrator): wszystkie samoloty ze wszystkich kont, wyszukiwanie, edycja i dodawanie samolotu do dowolnego konta.

= 1.27.1 =
* Strona produktu w sklepie bez paska bocznego (Ostatnie posty) – produkt na całą szerokość.

= 1.27.0 =
* Status: cennik w osobnej karcie pod statusem (wcześniej zachodził na status); napisy na przyciskach widoczne.
* Sklep: produkty AeroHangar dostają własne grafiki (jeśli nie mają zdjęcia).

= 1.26.0 =
* Zaplecze → Konta: liczba samolotów liczona z danych konta (także dodanych w przeglądarce). W edycji konta nowa sekcja „Samoloty na koncie” – edycja i dodawanie samolotów (administrator bez limitu); telefon pobiera zmiany przy synchronizacji.

= 1.25.0 =
* Nowe typy kont WordPress: Mechanik, Serwis, Dealer, Szkoła lotnicza (dostają też rolę Pilot z Pilot Logbook – logowanie w obu aplikacjach bez zmian). Wybór roli przy koncie ustawia pasujący plan.

= 1.24.1 =
* Edycja konta: rola WordPress wyświetlana po polsku (np. „Pilot” zamiast plb_pilot).

= 1.24.0 =
* Zaplecze → Konta: nowe okno edycji konta – nagłówek ze stanem, ponumerowane karty, przełączniki, uprawnienia brak/podgląd/edycja z gotowymi ustawieniami, klucz ukryty (Pokaż / Kopiuj).
* Status: nowe kafelki planów (równe, cena na pierwszym planie, limit i co zawiera); „Wybierz plan” wkłada plan do koszyka i od razu otwiera zamówienie.

= 1.23.2 =
* Kontakty/Katalog: wyszukiwanie na bieżąco (bez Enter), tytuł i liczba pozycji w jednym wierszu, wyszukiwarka pod spodem; dane kontaktu wyrównane. Flota, Baza i USTAWIENIA na granatowym pasku u góry.

= 1.23.1 =
* Kontakty: kliknięcie rozwija kontakt – adres, telefon, e-mail, strona, marki, przycisk Google Maps i mała mapa.

= 1.23.0 =
* Kontakty i Katalog: kompaktowy układ – wąskie menu z liczbami, tytuł i wyszukiwarka w jednym wierszu, kontakty w 2 kolumnach z ikonami zadzwoń / e-mail / strona / mapa.

= 1.22.2 =
* Kliknięcie tytułu „AeroHangar – logowanie” przenosi na Kartę (stronę główną panelu).

= 1.22.1 =
* Kontakty: promowany serwis (partner, ★) na początku listy, wyróżniony.

= 1.22.0 =
* Dolny pasek jak w aplikacji: Karta, Instrukcja, Serwis, Biuletyny (z licznikiem), Kontakty – z funkcjami aplikacji: wykonane przeglądy, historia, dziennik prac, status biuletynów, własne prędkości, notatki.

= 1.21.0 =
* Wyszukiwanie danych samolotu przez Claude (Anthropic, wyszukiwanie w internecie) – klucz w Ustawieniach; Claude ma pierwszeństwo przed Gemini.

= 1.20.4 =
* Rejestracja wpisana bez myślnika („SPRITE”) jest poprawiana na „SP-RITE”.

= 1.20.3 =
* Wyszukiwanie danych samolotu: nowsze modele Gemini, komunikat o błędzie dla administratora, błędy nie są zapamiętywane.

= 1.20.2 =
* Klucz Gemini: akceptowane także nowe formaty kluczy (z kropkami itp.); spacje i cudzysłowy z kopiowania są usuwane.

= 1.20.1 =
* Wyszukiwanie danych samolotu najpierw na stronach Flightradar24 i JetPhotos (przez Google); w propozycji linki do obu serwisów.

= 1.20.0 =
* Dodawanie samolotu: wyszukiwanie danych po rejestracji w internecie (adsbdb.com, Google przez Gemini – klucz w Ustawieniach) – propozycja typu, numeru seryjnego i roku do zatwierdzenia.

= 1.19.3 =
* Zdjęcie samolotu w pełnych proporcjach (bez przycinania), jak na JetPhotos.

= 1.19.2 =
* Własne zdjęcie samolotu z dysku albo z linku (do 2 MB), z podpisem autora. Większe odstępy między modułami karty.

= 1.19.1 =
* „Do kolejnego przeglądu” i „Ostatnie loty” obok siebie. Zdjęcie: gdy nie ma własnego ani zdjęcia rejestracji – zdjęcie poglądowe typu z Wikipedii.

= 1.19.0 =
* Karta samolotu jak w aplikacji: zdjęcie (własne albo z Planespotters.net), dane samolotu, najważniejsze prędkości z przełącznikiem kt / km/h, link „Ostatnie loty (Flightradar24)”.
* Reklama obok tytułu strony, tytuł mniejszy.

= 1.18.0 =
* Baza AeroHangar na stronie konta wygląda jak reszta strony: jasne menu, zaokrąglone przyciski, czcionka motywu.

= 1.17.1 =
* Uprawnienia zespołu AeroHangar działają tylko dla administratora i redaktorów – konto pilota/mechanika z nadaną wcześniej rolą zespołu nie widzi zaplecza.

= 1.17.0 =
* Zakładka „Katalog” dla wszystkich kont: biuletyny, typy samolotów, komunikaty i kontakty – tylko do odczytu, z wyszukiwaniem. Zaplecze (Baza AeroHangar) tylko dla administratora i redaktorów.

= 1.16.0 =
* Edycja samolotu w przeglądarce (Karta → „✎ Edytuj”).
* Baza AeroHangar tylko dla administratora i redaktorów (rola Redaktor dostaje uprawnienie zespołu AeroHangar); piloci, mechanicy i firmy nie mają zaplecza.
* Baza AeroHangar jako część strony: bez osobnego okna z własnym przewijaniem.

= 1.15.0 =
* Dodawanie samolotu w przeglądarce (Karta → „+ Dodaj samolot”): rejestracja, typ, numery seryjne, rok, nalot; aplikacja dostaje samolot przy synchronizacji. Limit samolotów wg planu.

= 1.14.0 =
* Klucze licencyjne: administrator tworzy klucze (AeroHangar → Klucze licencyjne), osoba wkleja klucz na stronie konta (Moje AeroHangar → Status) i dostęp włącza się od razu.

= 1.13.2 =
* Zaplecze AeroHangar (pozycja menu, zakładka „Baza AeroHangar”, adres /aerohangar-panel) tylko dla administratora, zespołu AeroHangar i kont mechaników.

= 1.13.1 =
* Strona konta mieści się w karcie motywu (nie wychodzi poza nią); zakładki zawsze jako przyciski.

= 1.13.0 =
* Baza AeroHangar (biuletyny, typy, kontakty, partnerzy…) na stronie konta – bez wchodzenia do zaplecza WordPress, także dla administratora.
* Strona konta na całą szerokość ekranu; „Moje AeroHangar” i „Klucz do aplikacji” pod przyciskiem ⚙ USTAWIENIA.
* Checklista: pola pomiarów w równej siatce, szerokie pola uwag.


= 1.12.1 =
* Logowanie na stronie AeroHangar działa z ochroną Jetpack Protect (pytanie matematyczne w formularzu).


= 1.12.0 =
* Checklisty przeglądów: zakładka „Checklista” na stronie klienta (piloci, mechanicy) – prace wypadające przy przeglądzie, odhaczanie, wartości pomiarów, uwagi, „nie dotyczy”, edycja listy dla samolotu, zakończenie przeglądu z protokołem do druku / PDF; zsynchronizowane z aplikacją.
* Poprawki checklist: propozycje z aplikacji i ze strony czekają w AeroHangar → Poprawki checklist; zatwierdzone trafiają do wspólnych list i zostają po codziennej aktualizacji z GitHuba.
* Dzienna aktualizacja dokłada nowe listy prac do istniejących typów samolotów.


= 1.11.0 =
* Strona klienta: zakładka „Karta” jak ekran główny aplikacji – samolot, ramka „Do kolejnego przeglądu” z listą prac, terminy, otwarte biuletyny, rotujący baner sponsora (REKLAMA) i partnerzy.
* Logowanie bezpośrednio na stronie AeroHangar (bez przechodzenia do wp-login.php), w stylu LOT; e-mail działa jako login.

= 1.10.0 =
* Panel wewnątrz WordPressa: działy jako pozycje menu AeroHangar (Pulpit, Biuletyny, Typy, Komunikaty, Kontakty, Partnerzy i reklamy, Konta użytkowników, Klucze aplikacji, Zgłoszenia i statystyki, Historia, Ustawienia, Informacje i produkty).
* „Konta pilotów” → „Konta użytkowników” z kategoriami: piloci/właściciele, mechanicy, szkoły lotnicze, dealerzy, serwisy, personel panelu, bez dostępu.
= 1.9.0 =
* Codzienna automatyczna aktualizacja z GitHuba (WP-Cron, rano): biuletyny i ich grupy, typy samolotów, katalog silników, listy ULC – bez sekretów GitHuba. Data ostatniej i następnej aktualizacji na stronie AeroHangar → Informacje.
= 1.8.2 =
* Naprawa: kopia danych z konta nie dawała się wczytać w aplikacji (puste pola speedOverrides/taskOverrides wysyłane jako [] zamiast {}).
= 1.8.1 =
* Nowe typy: Piper, Cessna, Cirrus, PZL (Wilga, Koliber, Iskierka), Socata (TB, Rallye) i silniki Lycoming, Continental, PZL-Franklin, AI-14RA. „Pobierz z GitHuba” w panelu pobiera też katalog silników.
= 1.8.0 =
* Panel → Konta pilotów: edycja danych konta (nazwa, imię, nazwisko, e-mail, telefon, rola WordPress), link do zmiany hasła, usuwanie kont (nie administratorów), „+ Nowe konto”.
= 1.7.1 =
* Jeden klucz dla AeroHangar i Pilot Logbook: klucz konta to osobisty klucz Pilot Logbook (plb_…); tworzenie, wymiana i unieważnianie działa w obu wtyczkach naraz. Klucze CNA-… nadal działają.
= 1.7.0 =
* AeroHangar → Klucze aplikacji (też Użytkownicy → Klucze aplikacji): wszystkie klucze widoczne w całości, kopiowanie, generowanie, wymiana, unieważnianie, wyszukiwarka, „Utwórz brakujące klucze”, wymiana starszych kluczy. Kolumna z kluczem na liście użytkowników i w panelu → Konta pilotów.
= 1.6.0 =
* Wygląd w stylu lot.com: granat, biel, jasne tło (panel, logowanie, konto).
* Limity: aplikacja bezpłatna dla 1 samolotu; właściciel do 3 samolotów, mechanik, szkoła, dealer i serwis bez limitu (informacja przy ofercie).
= 1.5.1 =
* Cały klucz aplikacji zawsze widoczny: strona konta, Moje konto i menu użytkownika (górny pasek) z kopiowaniem.
* engines.json (silniki) w danych dla aplikacji.
= 1.5.0 =
* Zaplecze dla klientów: piloci, mechanicy, szkoły, dealerzy i serwisy logują się do panelu (/index.php/aerohangar-panel) i widzą tylko działy przyznane przez administratora (podgląd lub edycja).
* Moje samoloty: samoloty z aplikacji, biuletyny spoza systemu i statusy biuletynów edytowane w przeglądarce, synchronizowane z aplikacją.
= 1.4.0 =
* Logowanie klientów: strona „AeroHangar – logowanie” ([aerohangar_login]) – status, klucz, flota z CSV, zapytania serwisowe, edycja wizytówki, statystyki.
* Możliwości konta ustawiane przez administratora (domyślnie według planu) i połączenie konta firmy z wizytówką w katalogu.
= 1.3.0 =
* Dostęp tylko płatny: klucz tylko dla kont z zakupem w WooCommerce lub dostępem przyznanym ręcznie; bez dostępu – oferta z przyciskami „Kup”, a stary klucz przestaje działać (HTTP 402).
* Szybkie przejście do panelu: pasek górny, przycisk w Moim koncie, adres /aerohangar-panel, klasy menu ah-panel / ah-guest / ah-user.
= 1.2.0 =
* AeroHangar → Informacje: przycisk „Utwórz / uzupełnij produkty AeroHangar” – 5 abonamentów miesięcznych (Pilot 10 zł, Mechanik 35 zł, Szkoła lotnicza 400 zł, Dealer 500 zł, Serwis 500 zł netto). Z WooCommerce Subscriptions – automatyczna płatność co miesiąc.
* Nowe plany: szkoła lotnicza, dealer, serwis.
* Limit samolotów i własnych typów w produkcie i przy koncie (konto ma pierwszeństwo).
= 1.1.1 =
* Naprawa krytycznego błędu przy instalacji (aktualizacja danych na „init”).
