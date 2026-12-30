# RMD Site Settings – Projektregeln

WordPress-Plugin von reichelt media.design: Basis-Einstellungen für Kundenseiten an einer Stelle (Einstellungen → Site settings, nur `manage_options`). Ersetzt u. a. „Disable Comments“. Repo: `github.com/reicheltmediadesign/wordpress-rmd-site-settings`, Lizenz GPL-2.0-or-later, Autor Philipp Reichelt. Aufbau und Release wie `rmd-backup-wordpress` (ohne npm/Build-Schritt).

## Aufbau

- `rmd-site-settings.php` Bootstrap (muss PHP-7-parsebar bleiben), `includes/` PSR-4 `RMD\SiteSettings\`.
- `includes/Domain/` ist **WordPress-frei** und wird mit plain PHPUnit getestet: `Settings` (einzige Stelle für die Datenform der Option `rmd_ss_settings`, `defaults()`/`parse()`), `CommentScope` (welcher Post-Typ ist kommentarfrei), `MenuAccess` (Zugriffsstufe pro Rolle), `MenuTree`, `AdminAccess`, `AppPasswords` (Rollen ohne Anwendungspasswörter), `UpdateStatus` (gespeicherte Release-Daten der Option `rmd_ss_release_dates`), `Report` (Statusbericht: Schlüssel/Adresse prüfen, Signatur, Payload `v: 1`, gespeichertes Ergebnis).
- `Settings` (Settings API, Gruppe `rmd_ss_settings_group`): jeder Tab postet nur seine Sektion, `sanitize()` übernimmt die übrigen aus dem gespeicherten Wert. `footer_text` per `wp_kses` (a, strong, em).
- Module in `includes/Modules/`, je eine `final` Klasse mit `init()`, die sich nur bei aktivem Schalter anmeldet: `Comments`, `CommentCleanup` (Löschwerkzeug, `admin-post.php?action=rmd_ss_delete_comments`), `Xmlrpc`, `HeadCleanup`, `AdminArea`, `SupportWidget` (Dashboard-Widget mit Kontaktdaten von reichelt media.design, Daten als Konstanten in der Klasse, Logo `assets/images/rmd-logo.svg`; einziger Schalter mit Default **an**). Neue Module: Sektion in `Domain\Settings::defaults()`, Klasse in `Modules/`, Tab in `Admin\SettingsPage`, `Plugin::boot()`.
- Kommentare: `Comments::commentable_post_types()` merkt sich die Post-Typen **vor** `remove_post_type_support` (wp_loaded Prio 1), sonst fehlen sie in der Auswahl. Kommentartyp `note` (Block-Editor-Notizen, WP 6.9+) nie sperren oder löschen; Notes hängen an `editor`-Support `notes`, nicht an `comments`.
- `MenuManager`: Rollen ohne `edit_theme_options` bekommen Menüzugriff. „Bearbeiten“ = WordPress-Bildschirm `nav-menus.php`; `edit_theme_options` wird per `user_has_cap` **nur** in diesem Request und den AJAX-Aktionen in `AJAX_ACTIONS` gewährt, `customize` dort auf `do_not_allow`, Design-Untermenüs werden ausgeblendet. Neue Core-AJAX-Aktionen der Menüverwaltung in `AJAX_ACTIONS` nachtragen. „Nur ansehen“ = eigene Seite `rmd-ss-menus`.
- Tab `overview` (Start-Tab, `Admin\Overview`, nur lesend, kein Formular): Sicherheitsempfehlungen und „Settings at a glance“. Die Einstufung (`action`/`hint`/`ok`) entscheidet allein das WordPress-freie `Domain\Advice::items()` aus einfachen Fakten; `Overview::facts()` sammelt sie (nur gespeicherte Werte, kein Netzwerkzugriff), `Overview::advice_text()` liefert Thema, Stand, Empfehlung und Link je Befund. Neue Prüfung: Fakt in `facts()`, Regel in `Advice::items()` (mit Test), Texte in `advice_text()`, README-Aufzählung und Übersetzung. Mindest-PHP in `Advice::MIN_PHP` (gleicher Wert wie die Schwelle im Dashboard `rmd-site-monitor`).
- Tab `security` hat drei Abschnitte: Anwendungspasswörter (Sektion `app_passwords` der Option), Updates und Statusbericht. Weitere Sicherheitsthemen kommen als Abschnitt dorthin, nicht als eigener Tab.
- `Updates`: Version, Update und Auto-Update kommen aus `get_plugins()`/`wp_get_themes()` und den Transients `update_plugins`/`update_themes` (kein Netzwerkzugriff beim Rendern). „Last updated“ holt `refresh()` nur auf Knopfdruck per `plugins_api()`/`themes_api()` (eine Anfrage je Plugin/Theme, Abbruch nach 20 s, Rest behält den alten Wert). Plugins mit `Update URI` oder fremder Update-ID werden nicht angefragt. Fehlertexte der API: `closed` = im Verzeichnis geschlossen, „not found“ = nicht im Verzeichnis. Die Tage seit dem letzten Release werden farbig gezeigt; Stufen in `UpdateStatus::AGE_LEVELS` (30/90/180/365 Tage, danach `stale`), Farben als `.rmd-ss-age-<stufe>` in `admin.css` – bei Änderung der Stufen auch den Erklärtext im Tab, die README und die Übersetzung anpassen.
- `Reporter` (Statusbericht an den Sammel-Endpunkt, Gegenstück: Projekt `rmd-site-monitor`, dort steht das Protokoll): **kein Schalter in den Einstellungen**, aktiv nur mit `RMD_SS_REPORT_URL` und `RMD_SS_REPORT_KEY` in der `wp-config.php` – Adresse und Schlüssel dürfen nie im Backend änderbar werden und die Adresse nie in den Code (Repo ist öffentlich). Nur Versand (`wp_remote_post`, keine Weiterleitungen), kein Endpunkt auf der Seite, die Antwort wird auf ein bekanntes Wort reduziert (`Report::result()`). Auslöser: WP-Cron täglich (`rmd_ss_send_report`), eine Minute nach `upgrader_process_complete`, Button (`admin-post.php?action=rmd_ss_send_report_now`). Im Netzwerk sendet nur die Hauptseite. Neue Felder im Bericht: `Report::payload()` **und** `Report::normalize()` in `rmd-site-monitor`, README-Aufzählung und Erklärtext im Tab nachziehen; nie Benutzer, E-Mail-Adressen, Inhalte, Pfade oder Keys aufnehmen. Site-Health-Befunde: eigenes tägliches Event `rmd_ss_check_health` (10 min vor dem Bericht, außerdem beim Button) ruft `WP_Site_Health::wp_cron_scheduled_check()` auf und sammelt über den Filter `site_status_test_result` Test, Überschrift und Status der nicht bestandenen Tests in `rmd_ss_health_issues` – bewusst getrennt vom Versand, weil die Prüfung Loopback-Requests macht und lange dauern kann; Beschreibungen (HTML) werden nie gesendet. Liest defensiv die Optionen `rmd_bwp_runs` und `rmd_bwp_profiles` sowie die geplanten Events `rmd_bwp_scheduled` von RMD Backup WordPress, ohne davon abzuhängen (`Report::backup_profiles()`: nur Zeitplan, Bestandteile, Remote-Schalter und Status/Dauer/Größe des letzten Laufs – nie Empfänger, Ausschlussmuster, Archivnamen oder Meldungen); Speichern der Profile löst wie ein Update einen Bericht nach einer Minute aus. Ebenso defensiv die Option `WpFastestCache` von WP Fastest Cache (`Report::cache_settings()`, Feld `cache`: nur die Schalter aus `CACHE_SWITCHES` und die Löschvariante für neue/aktualisierte Beiträge – nie Ausschlussregeln, CDN-Daten oder Pfade); die Bewertung gegen die empfohlene Konfiguration macht allein das Dashboard (`CacheCheck` in `rmd-site-monitor`), Speichern der Cache-Einstellungen löst ebenfalls einen Bericht aus. Zertifikat (`server.certificate`: `valid_from`, `valid_to`, `issuer`): `Reporter::certificate()` macht beim Sammeln einen TLS-Handshake zur eigenen Adresse (5 s, ohne Prüfung, damit auch ein abgelaufenes Zertifikat gemeldet wird; es wird nichts angefragt), `Report::certificate_facts()` übernimmt nur diese drei Werte; ohne HTTPS `null`, bei gesperrtem Loopback leere Werte. Ablaufwarnung und die Einschätzung „automatisch erneuert“ macht allein das Dashboard.
- Von außen erzwungene Maßnahmen (mu-plugins aus `rmd-wordpress/security`, andere Plugins) zeigt die Einstellungsseite angehakt und ausgegraut: `Xmlrpc::enforced_elsewhere()` bzw. `! wp_is_application_passwords_available()`. Deaktivierte Checkboxen werden nicht gesendet, deshalb trägt ein Hidden-Feld den gespeicherten Wert weiter.
- `AppPasswords`: Filter `wp_is_application_passwords_available_for_user`; gesperrt ist ein Benutzer nur, wenn **alle** seine Rollen in `app_passwords.disabled_roles` stehen (ohne Rolle: nicht betroffen). Abschalten löscht nichts; die Liste im Tab liest das Usermeta `_application_passwords` und löscht ausgewählte oder alle über `admin-post.php?action=rmd_ss_delete_app_passwords` (Status „Disabled“ = `wp_is_application_passwords_available_for_user` ist false, also auch bei seitenweiter Abschaltung).
- Admin-Hooks aus `wp-admin/includes/admin-filters.php` erst ab `admin_init` entfernen (die Datei lädt nach `init`).
- Zugriff: `manage_options`; jede Schreibaktion mit Nonce. Multisite: Einstellungen pro Site, Uninstall über alle Sites.

## Code-Regeln

- PHP 8.1+, WP 6.8+. WordPress-Coding-Standards (`phpcs.xml.dist`), Methoden snake_case, Präfix `rmd_ss_` / `RMD_SS_` / Namespace `RMD\SiteSettings`, Textdomain `rmd-site-settings`.
- Quellstrings Englisch, Übersetzung in `languages/rmd-site-settings-de_DE.po` (Sie-Form) von Hand nachziehen; `de_DE_formal` erzeugt `bin/make-i18n.sh` daraus (braucht WP-CLI; lokal nicht installiert, im Release-Workflow vorhanden).
- Version an drei Stellen: Plugin-Header, `RMD_SS_VERSION`, `readme.txt` (Stable tag). `bash bin/check-version.sh` prüft das.
- Kopfkommentar in `assets/css/*.css` listet die Klassen.

## Build und Prüfung

```powershell
composer phpcs         # PHPCS
composer test          # PHPUnit (Domain)
bash bin/check-version.sh
bash bin/build-zip.sh  # dist/rmd-site-settings.zip (Git Bash: zip, composer nötig)
```

Lokal testen: `.\bin\link-local.ps1 -WordPressPath "C:\xampp\htdocs\testwordpress"` legt eine Junction in `wp-content\plugins` an. Kundenseiten bekommen nur das Release-Zip.

## Git und Release

- Committen nur auf Anfrage, auf Feature-Branches; nie direkt auf `main`.
- Release: Versionen an allen Stellen erhöhen, `CHANGELOG.md` und `readme.txt` (Changelog) ergänzen, committen, Tag `vX.Y.Z` pushen. Der Workflow lintet, testet, baut Übersetzungen, erzeugt `rmd-site-settings.zip` und `update.json` und legt ein **Draft-Release** an. Beide Assets müssen am Release bleiben (Update-Check liest `releases/latest/download/update.json`).
- Den vom Workflow angelegten Entwurf bearbeiten (Releases → Entwurf → Stift), nicht neu anlegen.
- Bei jedem Release Titel `vX.Y.Z – <Kernänderung>` und Release Notes (Englisch, Markdown in Codeblock) mit ausgeben; Grundlage `git log <letzter Tag>..HEAD`.
- `gh` ist installiert (ggf. mit vollem Pfad `C:\Program Files\GitHub CLI\gh.exe`); Workflow-Status alternativ über `https://api.github.com/repos/reicheltmediadesign/wordpress-rmd-site-settings/actions/runs`.
- Topics fürs Repo: `wordpress`, `wordpress-plugin`, `comments`, `xmlrpc`, `security`.

## README

Nutzerorientiert (Features, Usage, Settings, Privacy, License). Kein Development-Abschnitt in der README; Build/Release steht hier.
