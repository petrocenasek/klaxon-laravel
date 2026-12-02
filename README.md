# klaxon/laravel

Knihovna pro Laravel, která zachytává chyby aplikace a přes frontu aplikace je posílá na server
[Klaxon](https://github.com/petrocenasek/klaxon-application) – centrální přehled chyb ze všech projektů
(odlehčená obdoba Sentry).

- PHP 8.2+, Laravel 11, 12 i 13. Žádné závislosti navíc (jen `illuminate/*` a HTTP klient Laravelu).
- **Nikdy nezpomalí ani neshodí aplikaci:** chyba se při zachycení jen zapíše do paměti a na konci požadavku vloží
  do fronty aplikace jako úloha `SendEvents`; na síť se v požadavku uživatele nesahá. Když fronta nejde použít
  (nedostupná databáze, fronta `sync`), počká chyba v záloze v `storage/klaxon`. Cokoli selže uvnitř knihovny,
  aplikace jede dál; do `error_log()` se za proces zapíše nejvýš jeden řádek.
- Opakování stejné chyby se slučuje: smyčka s 10 000 stejnými výjimkami skončí jako jedna událost s `count: 10000`.
- Hesla, tokeny, cookies a hlavička `Authorization` se nikdy neposílají; z těla požadavku jen názvy polí.

Protokol mezi knihovnou a serverem: `docs/protocol.md` v repozitáři serveru.

## Instalace

1. ```bash
   composer require klaxon/laravel
   php artisan klaxon:install
   ```

   `klaxon:install` publikuje `config/klaxon.php`, doplní proměnné do `.env.example`, ověří, že jde zapisovat
   do `storage/klaxon`, a podle fronty aplikace poradí, co nastavit.

2. Do `.env`:

   ```dotenv
   KLAXON_URL=https://klaxon.example.cz
   KLAXON_KEY=klx_…              # Klaxon → projekt → Klíče
   # aplikace bez workeru (queue:work) navíc:
   KLAXON_QUEUE=klaxon           # vlastní fronta – zpracuje ji scheduler nebo šťouchnutí
   KLAXON_POKE_SECRET=…          # šťouchání: stejné tajemství vyplnit v Klaxonu u projektu spolu s URL
   ```

3. `php artisan klaxon:test` – pošle testovací chybu hned (mimo frontu) a vypíše odpověď serveru.
   Chyba se objeví v přehledu projektu.

Nic dalšího není potřeba: knihovna se zaregistruje sama (package discovery) a zachytává vše, co Laravel loguje
od úrovně `warning` – neošetřené výjimky, `report($e)` i ruční `Log::warning()`/`Log::error()`. Úpravy
v `bootstrap/app.php` netřeba. Fronta aplikace nesmí být `sync` (`QUEUE_CONNECTION=database` stačí).

## Jak se chyby odesílají

Opakování stejné chyby se v rámci požadavku sečte; na konci požadavku, příkazu nebo úlohy jde do fronty aplikace
úloha `Klaxon\Laravel\Queue\SendEvents` (dávky nejvýš 25 událostí). Ta je pošle přes HTTPS (gzip, timeout 5 s).
Kdo úlohu zpracuje, podle toho, co aplikace má:

| Cesta | Jak | Kdy |
|---|---|---|
| **queue** | `queue:work` aplikace – úloha odejde hned, jak na ni přijde řada | aplikace má worker (výchozí fronta; s `KLAXON_QUEUE` musí worker poslouchat i ji) |
| **schedule** | balíček zaregistruje `klaxon:flush` každou minutu: zpracuje vlastní frontu `KLAXON_QUEUE` a zálohu | cron bez workeru – `KLAXON_QUEUE=klaxon` |
| **poke** | server Klaxon každou minutu zavolá `POST /_klaxon/flush` s HMAC podpisem; knihovna zpracuje vlastní frontu a zálohu a vrátí svůj stav | bez workeru i cronu – `KLAXON_QUEUE=klaxon`, `KLAXON_POKE_SECRET` a v Klaxonu URL `https://aplikace/_klaxon/flush` |

`klaxon:flush` a šťouchnutí zpracují jen vlastní frontu `KLAXON_QUEUE`, nikdy sdílenou frontu aplikace.

Šťouchání se hodí i aplikaci s cronem – jako kontrola, že žije (server ji sám zavolá, nečeká na heartbeat).
Když `klaxon:flush` ze scheduleru běžel v posledních 3 minutách, šťouchnutí frontu nezpracovává a jen vrátí
stav (`flushed.status = skipped`). Kdyby cron přestal běžet, šťouchnutí odesílání samo převezme.

Úlohu odešle ten proces, který ji zpracuje, s **jeho** `KLAXON_KEY`. Víc aplikací se společnou frontou (jeden Redis
a Horizon pro API i administraci) proto patří do jednoho projektu v Klaxonu se stejným klíčem – aplikace se rozliší
podle adresy požadavku. Kdo chce projekty oddělené, dá každé aplikaci vlastní `KLAXON_QUEUE` a worker.

Úloha nikdy nevyhodí výjimku (nic ve `failed_jobs`, nic v logu): když server neodpovídá, odloží se o 1, 2, 4 …
nejvýš 60 minut; při neplatném klíči o hodinu. Události starší 7 dní se zahazují. Záloha má strop 1 000 souborů /
20 MB; zahozené se počítají a server je ukazuje v detailu projektu. Po úspěšném odeslání (nejvýš jednou za 5 minut)
jde na server i *heartbeat* – verze knihovny, release, stav fronty a zálohy, poslední chyba odesílání.

## Konfigurace

| Proměnná | Výchozí | Význam |
|---|---|---|
| `KLAXON_ENABLED` | `true` | hlavní vypínač |
| `KLAXON_URL` | – | adresa serveru Klaxon |
| `KLAXON_KEY` | – | serverový klíč projektu; bez URL nebo klíče knihovna nedělá vůbec nic |
| `KLAXON_ENVIRONMENT` | `APP_ENV` | prostředí (`production`, `staging` …) |
| `KLAXON_RELEASE` | automaticky | verze aplikace; jinak `version` z `composer.json`, jinak krátký hash z `.git/HEAD` |
| `KLAXON_LEVEL` | `warning` | minimální úroveň logu, která se posílá |
| `KLAXON_QUEUE_CONNECTION` | `QUEUE_CONNECTION` | spojení fronty pro úlohy `SendEvents` |
| `KLAXON_QUEUE` | výchozí fronta | vlastní fronta; bez workeru nastavit (např. `klaxon`) |
| `KLAXON_POKE_SECRET` | – | zapne route pro šťouchání |
| `KLAXON_SEND_USER_PII` | `false` | posílat jméno a e-mail uživatele (jinak jen ID) |
| `KLAXON_SCHEDULE` | `true` | registrovat `klaxon:flush` do scheduleru |
| `KLAXON_BREADCRUMBS_QUERIES` | `false` | přidávat do stopy před chybou i SQL dotazy (bez hodnot) |
| `KLAXON_CAPTURE_IN_TESTS` | `false` | zachytávat i během testů aplikace (`APP_ENV=testing`) |

Ostatní je v `config/klaxon.php` (po `klaxon:install`): ignorované třídy výjimek (`ignore_exceptions`), další
filtrované klíče (`scrub_keys`), posílané hlavičky, stropy zálohy a velikosti událostí.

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
| `klaxon:flush` | zpracuje vlastní frontu Klaxonu a zálohu, pošle heartbeat (volá ho scheduler; `--timeout=30`) |
| `klaxon:status` | konfigurace (bez klíče), čekající a zahozené události, poslední úspěch a chyba, pozastavení, režimy |

## Vývoj

```bash
composer install
vendor/bin/phpunit
```

Testy běží přes Orchestra Testbench; kompatibilita se ověřuje i na Laravelu 11 a 12 (testbench 9 a 10).

Zkoušení v aplikaci vedle sebe bez vydání verze: do `composer.json` aplikace
`"repositories": [{ "type": "path", "url": "../Klaxon/library/laravel" }]` a `composer require klaxon/laravel:@dev`.

Verze: tag `vX.Y.Z` na `develop` (konstanta `Klaxon::VERSION` musí sedět s tagem); Packagist si ho načte sám.

## Licence

MIT, viz [LICENSE](LICENSE).
Vzorové hodnoty otisku v `tests/Fixtures/fingerprint-vectors.json` jsou kopie ze serveru (`docs/`) a musí
s ní zůstat shodné.
