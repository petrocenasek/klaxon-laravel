# klaxon/laravel

Knihovna pro Laravel, která zachytává chyby aplikace a se zpožděním je posílá na server
[Klaxon](https://github.com/petrocenasek/klaxon-application) – centrální přehled chyb ze všech projektů
(odlehčená obdoba Sentry).

- PHP 8.2+, Laravel 11, 12 i 13. Žádné závislosti navíc (jen `illuminate/*` a HTTP klient Laravelu).
- **Nikdy nezpomalí ani neshodí aplikaci:** chyba se při zachycení jen zapíše do souboru v `storage/klaxon`,
  na síť se v požadavku uživatele nesahá. Cokoli selže uvnitř knihovny, aplikace jede dál; do `error_log()`
  se za proces zapíše nejvýš jeden řádek.
- Opakování stejné chyby se slučuje: smyčka s 10 000 stejnými výjimkami skončí jako jedna událost s `count: 10000`.
- Hesla, tokeny, cookies a hlavička `Authorization` se nikdy neposílají; z těla požadavku jen názvy polí.

Protokol mezi knihovnou a serverem: `docs/protocol.md` v repozitáři serveru.

## Instalace

1. Repozitář balíčku do `composer.json` aplikace (zatím bez Packagistu):

   ```json
   "repositories": [
       { "type": "vcs", "url": "https://github.com/petrocenasek/klaxon-laravel.git" }
   ]
   ```

   Pro vývoj vedle sebe stačí místo toho `{ "type": "path", "url": "../Klaxon/library/laravel" }`.
   U soukromého repozitáře potřebuje Composer token pro GitHub (`composer config github-oauth.github.com <token>`).

2. ```bash
   composer require klaxon/laravel:dev-develop
   php artisan klaxon:install
   ```

   `klaxon:install` publikuje `config/klaxon.php`, doplní proměnné do `.env.example` a ověří, že jde zapisovat
   do `storage/klaxon`.

3. Do `.env`:

   ```dotenv
   KLAXON_URL=https://klaxon.example.cz
   KLAXON_KEY=klx_…              # Klaxon → projekt → Klíče
   # aplikace bez cronu navíc:
   KLAXON_POKE_SECRET=…          # stejné tajemství vyplnit v Klaxonu u projektu spolu s URL pro šťouchání
   ```

4. `php artisan klaxon:test` – pošle testovací chybu hned (mimo frontu) a vypíše odpověď serveru.
   Chyba se objeví v přehledu projektu.

Nic dalšího není potřeba: knihovna se zaregistruje sama (package discovery) a zachytává vše, co Laravel loguje
od úrovně `error` – neošetřené výjimky, `report($e)` i ruční `Log::error()`. Úpravy v `bootstrap/app.php` netřeba.

## Jak se chyby odesílají

Zachycená chyba čeká v `storage/klaxon/spool/` a odešle ji *flusher* dávkou přes HTTPS (gzip, timeout 5 s).
Spouštěče fungují současně, zámek zajistí, že odesílá vždy jen jeden proces:

| Režim | Jak | Kdy použít |
|---|---|---|
| **schedule** | balíček sám zaregistruje `klaxon:flush` každou minutu do Laravel scheduleru | aplikace má cron (`schedule:run`) |
| **poke** | server Klaxon každou minutu zavolá `POST /_klaxon/flush` s HMAC podpisem; knihovna odešle frontu a vrátí svůj stav | aplikace bez cronu – nastavit `KLAXON_POKE_SECRET` a v Klaxonu URL `https://aplikace/_klaxon/flush` |
| **lottery** | po odeslání odpovědi uživateli s pravděpodobností 1:100 (jen neprázdná fronta, jen PHP-FPM/LiteSpeed/FrankenPHP) | záloha; na mod_php se nespouští, aby uživatel nečekal |

Při odesílání (nejvýš jednou za 5 minut, i s prázdnou frontou) jde na server i *heartbeat* – verze knihovny,
release, stav fronty a poslední chyba odesílání. Klaxon tak pozná, že klient žije, i když chyby nejsou.

Když server neodpovídá, knihovna to zkouší znovu po 1, 2, 4 … nejvýš 60 minutách; při neplatném klíči odesílání
na hodinu pozastaví. Fronta má strop 1 000 souborů / 20 MB, události starší 7 dní se zahazují; zahozené se počítají
a server je ukazuje v detailu projektu.

## Konfigurace

| Proměnná | Výchozí | Význam |
|---|---|---|
| `KLAXON_ENABLED` | `true` | hlavní vypínač |
| `KLAXON_URL` | – | adresa serveru Klaxon |
| `KLAXON_KEY` | – | serverový klíč projektu; bez URL nebo klíče knihovna nedělá vůbec nic |
| `KLAXON_ENVIRONMENT` | `APP_ENV` | prostředí (`production`, `staging` …) |
| `KLAXON_RELEASE` | automaticky | verze aplikace; jinak `version` z `composer.json`, jinak krátký hash z `.git/HEAD` |
| `KLAXON_LEVEL` | `error` | minimální úroveň logu, která se posílá |
| `KLAXON_POKE_SECRET` | – | zapne route pro šťouchání |
| `KLAXON_LOTTERY` | `100` | odeslání po odpovědi s pravděpodobností 1:N, `0` = vypnuto |
| `KLAXON_SEND_USER_PII` | `false` | posílat jméno a e-mail uživatele (jinak jen ID) |
| `KLAXON_SCHEDULE` | `true` | registrovat `klaxon:flush` do scheduleru |
| `KLAXON_BREADCRUMBS_QUERIES` | `false` | přidávat do stopy před chybou i SQL dotazy (bez hodnot) |
| `KLAXON_CAPTURE_IN_TESTS` | `false` | zachytávat i během testů aplikace (`APP_ENV=testing`) |

Ostatní je v `config/klaxon.php` (po `klaxon:install`): ignorované třídy výjimek (`ignore_exceptions`), další
filtrované klíče (`scrub_keys`), posílané hlavičky, limity fronty a velikosti událostí.

## Co se posílá

- zpráva a řetěz výjimek (max 5) se stack trace – cesty relativně ke kořeni aplikace, rámce z `vendor/` odlišené,
  u 10 nejvyšších rámců aplikace ±5 řádků kódu;
- **HTTP:** metoda, URL (citlivé parametry filtrované), route, Referer, vybrané hlavičky, názvy polí těla;
- **Livewire/Filament:** u `/livewire/update` název komponenty a volaná metoda – jinak by všechny chyby
  vypadaly jako „POST /livewire/update“; skutečnou stránku ukazuje Referer;
- **konzole:** příkaz a argumenty (hodnoty voleb jako `--password` filtrované); **fronta:** třída jobu, fronta, pokus;
- **uživatel:** jen ID (jméno a e-mail jen s `KLAXON_SEND_USER_PII=true`);
- kontext z logovacího volání (`Log::error('…', ['order_id' => 42])`);
- **stopa před chybou** (breadcrumbs): posledních 30 záznamů logu pod hranicí odesílání, volitelně SQL dotazy;
- prostředí, release a runtime (PHP, Laravel, hostname, SAPI).

Hodnoty pod klíči `password`, `password_confirmation`, `token`, `_token`, `secret`, `api_key`, `authorization`,
`cookie`, `set-cookie`, `x-csrf-token`, `x-xsrf-token`, `session` (a z `scrub_keys`) se nahradí `[Filtered]`,
bez ohledu na velikost písmen a hloubku. Cookies a hodnoty z `.env` se neposílají nikdy.

### Vlastní seskupení

Chyby se na serveru seskupují podle typu výjimky a míst v kódu (bez čísel řádků), u zpráv z logu podle
normalizované zprávy. Vlastní otisk jde vynutit:

```php
Log::error("Synchronizace zakázky {$id} vypršela", ['klaxon_fingerprint' => 'orders-sync-timeout']);
```

## Příkazy

| Příkaz | Co dělá |
|---|---|
| `klaxon:install` | publikuje konfiguraci, doplní `.env.example`, ověří zapisovatelnost `storage/klaxon` |
| `klaxon:test` | vytvoří testovací výjimku a synchronně ji odešle; vypíše odpověď serveru |
| `klaxon:flush` | odešle frontu (volá ho scheduler; `--timeout=30`) |
| `klaxon:status` | konfigurace (bez klíče), čekající a zahozené události, poslední úspěch a chyba, pozastavení, režimy |

## Vývoj

```bash
composer install
vendor/bin/phpunit
```

Testy běží přes Orchestra Testbench; kompatibilita se ověřuje i na Laravelu 11 a 12 (testbench 9 a 10).
Vzorové hodnoty otisku v `tests/Fixtures/fingerprint-vectors.json` jsou kopie ze serveru (`docs/`) a musí
s ní zůstat shodné.
