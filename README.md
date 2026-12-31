# central-catalog — fundação backend PHP + SQLite

Backend central pentru proiectul tvul: primește datele de la scannerul
Python (`E:\tvtester`) prin HTTPS și le persistă într-o bază SQLite
locală.

> **Acest proiect este separat de scanner.** Nu are dependente la cod
> PHP al scannerului și nu se commită în `peceteion-arch/tvul`.

## Scop

- Recepție, validare și stocare a payloadurilor de la scanner (în etapă
  ulterioară — nu încă).
- O fundație solidă (config, DB, HTTP) pentru etapele care vor veni.

## Cerințe

- PHP **8.0.30** (NTS x64) — orice build 8.0+ cu `pdo_sqlite` este OK.
- SQLite **3.33+** cu extensiile `pdo_sqlite` și `sqlite3` active.
- Nicio dependență externă (fără Composer, fără framework).

Verificare rapidă:

```powershell
E:\RUN\php80\php.exe -v
E:\RUN\php80\php.exe -m | findstr /i "pdo_sqlite sqlite3"
```

## Structura proiectului

```
central-catalog/
├── public/
│   ├── index.php          # Front controller (single entry point)
│   └── .htaccess          # Rewrite + header de securitate pentru Apache
├── src/
│   ├── Database/
│   │   └── Connection.php # PDO SQLite (foreign_keys ON)
│   ├── Http/
│   │   ├── Request.php    # Încapsularea cererii (metodă + cale + query)
│   │   ├── Response.php   # Răspuns JSON (status + headers + payload)
│   │   └── Router.php     # Înregistrare / dispatch rute
│   └── Support/
│       └── Config.php     # Încarcă config din config/app.php
├── config/
│   └── app.php            # Configurația (env, db_path, log_dir)
├── database/
│   └── migrations/        # Loc pentru migrații SQL viitoare (gol)
├── var/                   # Rădăcină pentru artefactele runtime (în afara public/)
├── tests/
│   └── smoke.php          # Teste smoke CLI (10 verificări)
├── .gitignore
└── README.md
```

- `var/` este locul unde bazele de date locale și logurile ajung în
  mod implicit. **Nicio cale din `var/` nu trebuie să fie accesibilă
  din browser** (vezi „Document root pe cPanel” mai jos).
- `src/`, `config/`, `database/` nu sunt sub document root.

## Configurare locală

Configurația se face prin `config/app.php` și se poate suprascrie cu
variabile de mediu:

| Variabilă   | Implicație                              |
|-------------|-----------------------------------------|
| `APP_ENV`   | `development` (default) sau `production` |
| `DB_PATH`   | Calea bazei (default: `var/data/app.sqlite`) |
| `LOG_DIR`   | Directorul de log (default: `var/log/`) |

Exemplu de rulare locală cu mediul de producție și DB custom:

```powershell
$env:APP_ENV="production"; $env:DB_PATH="E:\central-catalog\var\data\app.sqlite"
E:\RUN\php80\php.exe -S 127.0.0.1:8080 -t E:\central-catalog\public
```

## Rularea testelor

```powershell
cd E:\central-catalog
E:\RUN\php80\php.exe tests\smoke.php
```

Rezultatul se afișează în console. `exit 0` = toate testele au trecut,
`exit 1` = cel puțin o verificare a eșuat.

Lint pentru toate fișierele PHP:

```powershell
Get-ChildItem -Path E:\central-catalog\src,E:\central-catalog\public,E:\central-catalog\config,E:\central-catalog\tests -Recurse -Filter *.php | ForEach-Object {
    E:\RUN\php80\php.exe -l $_.FullName
}
```

## Server local pentru verificare

PHP-ul are un server integrat **pentru dezvoltare locală**. Nu îl
folosi în producție:

```powershell
E:\RUN\php80\php.exe -S 127.0.0.1:8080 -t E:\central-catalog\public
```

Apoi verifici:

```powershell
Invoke-WebRequest http://127.0.0.1:8080/api/health -UseBasicParsing | Select -ExpandProperty Content
# alege:
curl http://127.0.0.1:8080/api/health
```

În producție folosești Apache (cPanel) — serverul PHP integrat nu este
o soluție recomandată pentru servicii publicate.

## Endpoint `/api/health`

`GET /api/health`

Verifică:
1. configurarea se încarcă.
2. baza de date SQLite este accesibilă.

Răspuns în condiții de succes (HTTP 200):

```json
{
    "status": "ok",
    "service": "central-catalog",
    "database": { "available": true },
    "timestamp": "2026-12-04T00:00:00Z"
}
```

Când baza nu este accesibilă (HTTP 503):

```json
{
    "status": "error",
    "error": "Baza de date nu este disponibilă."
}
```

Răspunsurile **nu expun** calea absolută a bazei, stack trace sau
detalii interne.

## Configurare pe Namecheap / cPanel

### A. Document root-ul pe `public/` (singura varianta corectă)

Document root-ul trebuie să indice **exclusiv** către directorul `public/`.
Directoarele `src/`, `config/`, `database/`, `var/` și metadatele `.git/` trebuie
să rămână în afara document root — nu trebuie copiate sub `public_html/` și
nu trebuie redirecționate printr-un fișier `.htaccess` în rădăcina repository-ului.

1. Dacă cPanel permite document root personalizat (Subdomains sau opțiunea
   „Document Root”), creați un subdomeniu (ex. `api.alea.ale.ro`) cu document
   root indicat direct la directorul `public/` (ex. `public_html/central-catalog/public`).

2. Nu mutați întregul repository sub `public_html` și nu folosiți un redirect
   de la rădăcina repository-ului către `public/` — asta ar expune directoarele
   private sub document root.

### B. Alternativă dacă document root-ul nu poate fi schimbat

Document root-ul **nu trebuie niciodată** să indice la rădăcina
repository-ului, iar publicarea întregului repository în document root
este **nesigură**. Blocarea câtorva extensii (`.sqlite`, `.log`, `.env`)
prin `FilesMatch` nu constituie o protecție suficientă — directoarele
private trebuie plasate **fizic în afara document root**, nu doar
mascate.

Dacă cPanel nu permite document root personalizat, plasați proiectul
astfel încât directoarele private rămân în afara `public_html`, iar
numai conținutul `public/` este expus:

```
~/public_html/central-catalog/          <- document root (numai public)
└── (conținut = conținutul directorului public/)
~/apps/central-catalog/                 <- repository-ul complet (în afara public_html)
├── src/  config/  database/  var/
└── public/
```

Practic: copiați conținutul lui `public/` în document root și păstrați
repository-ul (cu `src/`, `config/`, `database/`, `var/` și `.git/`)
în afara lui. Dacă hostingul are `Subdomains` sau un panou de tip
cPanel/RunCloud cu document root configurabil, folosiți opțiunea (A)
direct — este varianta preferată.

2. Asigurați-vă că `var/data/` este **scriibil** de utilizatorul Apache
   (ex. `chown apache:apache var/data` sau `chmod 775 var/data`,
   conform politicilor de securitate ale cPanel).
3. `var/log/` trebuie să fie și ea scriibilă pentru log.

### Regula de aur: document root exclusiv pe `public/`

- Document root-ul trebuie să indice **exclusiv** către directorul
  `public/`.
- Directoarele `src/`, `config/`, `database/`, `var/` și metadatele
  `.git/` trebuie să rămână în afara document root.
- Dacă hostingul nu permite document root personalizat, plasați
  proiectul astfel încât directoarele private să fie în afara
  `public_html`, iar **numai conținutul `public/`** să fie expus.
- Mascarea câtorva extensii prin `FilesMatch` nu este o protecție
  suficientă pentru publicarea repository-ului complet.
- Baza SQLite și logurile nu ajung niciodată în document root, pentru
  că `var/` este în afara lui.

### Permisiuni pentru `var/`

Directorul `var/` trebuie să fie **scriibil** de procesul PHP:

```bash
chmod 775 var var/data var/log
chown -R <user-apache>:<group-apache> var
```

Pe cPanel, utilizatorul Apache este de obicei `nobody`, `apache` sau
numele contului cPanel. Verificați prin `ps aux | grep httpd`.

### Baza de date în afara document root

Fișierul `.sqlite` trebuie să fie în afara document root. În configurația
implicită, `DB_PATH` este `var/data/app.sqlite` (în afara `public/`).
Dacă document root-ul este `public_html/central-catalog/` (rădăcina
repository-ului), fișierul este teoretic accesibil la
`/var/data/app.sqlite` — de aceea **nu** este o practică recomandată.
Folosiți exclusiv document root pe `public/` (opțiunea A) sau plasați
repository-ul în afara `public_html` (opțiunea B).

## Playlist master (`/playlist.m3u`)

Linkul stabil `/iptv/<public_id>.m3u8` face doar redirect 302 spre streamul curent și **nu
poate transporta refererul**; multe CDN-uri răspund 403 fără el. De aceea playerul trebuie să
primească refererul din playlist (`#EXTVLCOPT:http-referrer=...`). Playlistul se generează la
cerere:

```
GET /playlist.m3u?key=<playlist_token>
```

- Cheia se pune în `config/secrets.php` (vezi `config/secrets.example.php`), minimum 16 caractere,
  fără spații. **Fără `playlist_token` endpointul este dezactivat (404).**
- Linkurile din playlist folosesc `PUBLIC_BASE_URL` (ex. `https://tv.exemplu.ro`); dacă lipsește,
  se deduce din headerul `Host` al cererii.
- Intră canalele văzute de scanner, din surse active. Refererul e cel al streamului ales acum
  (aceeași alegere ca la redirect). Un canal fără stream utilizabil apare fără referer; după ce
  scannerul îl reîmprospătează, descarcă din nou playlistul.
- Test: `php tests/playlist.php`.

## Invitații și creare cont (`/register`)

Nu există înregistrare publică: contul se creează doar cu un cod generat de administrator.

```powershell
E:\RUN\php80\php.exe database\migrate.php
E:\RUN\php80\php.exe database\invites.php generate --days=7
E:\RUN\php80\php.exe database\invites.php list
E:\RUN\php80\php.exe database\invites.php revoke 3
```

- În producție (`APP_ENV=production`) pagina cere HTTPS.
- Limită: 5 încercări nereușite / 15 minute / adresă IP.
- Nu există încă login sau resetare de parolă.
- Test: `php tests/invitations.php`.

## Ce NU este implementat încă

Această etapă nu include:

- autentificare / Bearer token;
- utilizatori, admini;
- catalog de canale;
- surse și streamuri;
- endpoint-ul `/api/scanner/sync`;
- procesare payload Python;
- idempotency, scan ID;
- stream proxy, VOD/catch-up;
- interfață web de administrare.

Acestea sunt etape separate, după ce fundação se stabilește.

## Licență

Interne.
