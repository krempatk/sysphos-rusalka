# ii) Analýza funkčních požadavků

**Informační systém RUSALKA (IS Sysphos)** – *Systémová podpora pro vyrovnanou bilanci fosforu v rybničních soustavách*  
**Projekt TA ČR:** SS07010043

---

## 1. Účel systému a kontext problému

Cílem informačního systému RUSALKA je vytvořit jednotnou digitální platformu pro podporu udržitelného hospodaření na rybnících a vyhodnocování bilance celkového fosforu ($P_{\text{celk}}$) v rybničních soustavách. Systém propojuje tři klíčové oblasti, které byly dosud řešeny odděleně:

1. **Pasportní a prostorová evidence rybníků** (vazba na katastrální, hydrologické a organizační struktury – hospodařící subjekt, středisko, bašta, povodí, ORP, kraj).
2. **Hospodářská evidence a bilance fosforu (modul Rybníkář)** – výpočet vstupů a výstupů fosforu v jednoletých i víceletých cyklech, výpočet indikátorů hospodaření a oddělené zobrazení agregované DRP bilance pro účely vodoprávního řízení bez vyzrazení obchodně citlivých detailů rybářského hospodaření.
3. **Monitoring kvality vody a analytika** – sběr, sdílení a vizualizace měření z rybničních i říčních profilů v kombinaci s externími mapovými a satelitními zdroji.

---

## 2. Cílové skupiny uživatelů a matice oprávnění

Systém implementuje dvoustupňový model oprávnění:
1. **Funkční oprávnění k modulům (RBAC)** – 16 granulárních oprávnění rozdělených do 4 modulů (*Rybníky*, *Rybníkář*, *Monitoring*, *Administrace*).
2. **Rozsahy přístupu k datům (`access_policies` / Row-Level Security)** – určují, které záznamy a v jakém detailu uživatel vidí.

### 2.1 Přehled rolí a přístupových politik

| ID | Role | Rybníky (`ponds`) | Hospodářská data (`balance_detail`) | Monitoring (`monitoring`) | Uživatelé (`contacts`) |
| :-: | :--- | :--- | :--- | :--- | :--- |
| 1 | Programátor / Vývojář | Všechny (`all`) | Plná data (`full`) | Všechny (`all`) | Globální (`all`) |
| 2 | Čtení | Všechny (`all`) | Agregovaná DRP (`drp_aggregate`) | Všechny (`all`) | Subjekt (`subject`) |
| 3 | Superadmin | Všechny (`all`) | Plná data (`full`) | Všechny (`all`) | Globální (`all`) |
| 4 | Admin subjektu | V gesci subjektu (`subject`) | Plná data (`full`) | V gesci subjektu (`subject`) | Subjekt (`subject`) |
| 5 | Rybář / Rybníkář | V gesci subjektu (`subject`) | Plná data (`full`) | V gesci subjektu (`subject`) | Subjekt (`subject`) |
| 6 | Správce povodí | V gesci povodí/toků (`subject`) | Agregovaná DRP (`drp_aggregate`) | V gesci subjektu (`subject`) | Subjekt (`subject`) |
| 7 | Státní správa / samospráva | Všechny (`all`) | Agregovaná DRP (`drp_aggregate`) | Všechny (`all`) | Subjekt (`subject`) |
| 8 | Vědecká obec | Všechny (`all`) | Agregovaná DRP (`drp_aggregate`) | Všechny (`all`) | Subjekt (`subject`) |

### 2.2 Matice modulových oprávnění

| Modul / Oprávnění | ID | DEV | SA | AS | RYB | SP | SS | VO | ČT |
| :--- | :-: | :-: | :-: | :-: | :-: | :-: | :-: | :-: | :-: |
| Rybníky – Číst | 1 | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| Rybníky – Editovat | 2 | ✓ | – | ✓ | – | – | – | – | – |
| Rybníky – Mazat | 3 | ✓ | – | – | – | – | – | – | – |
| Rybníkář – Číst data bilance | 11 | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | –* | –* |
| Rybníkář – Zapisovat / editovat bilanci | 12 | ✓ | – | ✓ | ✓ | – | – | – | – |
| Rybníkář – Mazat bilanci | 13 | ✓ | – | ✓ | ✓ | – | – | – | – |
| Monitoring – Číst měření a profily | 4 | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| Monitoring – Zapisovat / editovat měření | 5 | ✓ | – | ✓ | ✓ | ✓ | ✓ | – | – |
| Monitoring – Mazat měření | 6 | ✓ | – | ✓ | – | – | – | – | – |
| Monitoring – Export dat | 10 | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | – |
| Monitoring – Zakládat profily | 14 | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | – | – |
| Monitoring – Editovat profily | 15 | ✓ | ✓ | ✓ | ✓ | ✓ | – | – | – |
| Monitoring – Mazat profily | 16 | ✓ | – | ✓ | – | ✓ | – | – | – |
| Administrace – Číst | 7 | ✓ | ✓ | ✓ | – | – | – | – | ✓ |
| Administrace – Editovat | 8 | ✓ | ✓ | ✓ | – | – | – | – | – |
| Administrace – Mazat | 9 | ✓ | ✓ | ✓ | – | – | – | – | – |

*\* Role s oprávněním `1` (Číst rybníky) a politikou `balance_detail = drp_aggregate` mají přístup ke čtení agregované DRP bilance.*

---

## 3. Funkční požadavky (FP)

### 3.1 Autentizace, uživatelé a role
- **FP-01 Přihlášení a správa relace:** Uživatel se přihlašuje e-mailem a heslem; heslo je ověřováno proti bezpečnému hashi. Relace automaticky expiruje po 2 hodinách nečinnosti.
- **FP-02 Správa rolí a politik přístupu:** Globální administrátor může vytvářet a upravovat role, přidělovat jim modulová oprávnění i datové politiky (`ponds`, `balance_detail`, `monitoring`, `contacts`) a exportovat matici oprávnění do formátu `.xlsx`.
- **FP-03 Hierarchické přiřazení uživatelů k subjektům:** Každý uživatel může být navázán na subjekt z číselníku (hospodařící subjekt, středisko, bašta, ORP, kraj, správce povodí), čímž se automaticky omezí jeho datový rozsah.

### 3.2 Evidence rybníků a mapový přehled
- **FP-04 Pasport rybníků:** Systém eviduje identifikační, katastrální, hydrologické a organizační atributy rybníků včetně GPS souřadnic, OSM ID a ZABAGED ID.
- **FP-05 Správa dokumentů rybníka:** K rybníkům lze nahrávat, kategorizovat, stahovat a měkce mazat přílohy (dokumenty).
- **FP-06 Interaktivní mapa a analytický dashboard:** Dashboard zobrazuje rybníky v mapě pomocí GeoJSON vrstev a umožňuje zobrazit časové řady kvality vody z interního monitoringu i externího API (`rwqforecast.com`).

### 3.3 Bilance fosforu a hospodaření (modul Rybníkář)
- **FP-07 Strukturovaná evidence bilance:** Systém umožňuje pro každý rybník a rok evidovat opakovatelné řádky v definovaných modulech (*Vstupy*, *Výstupy*, *Doplňkové*) a skupinách (*Obsádka*, *Přikrmování*, *Hnojení*, *Výlov*, *Bahno*, *Rybožraví predátoři* aj.).
- **FP-08 Výpočet bilance fosforu ($P_{\text{celk}}$):** Systém automaticky přepočítává $P_{\text{celk}}$ [kg/rok] a [kg/ha/rok] na základě bilančních konstant a plochy rybníka, odděluje odtěžení bahna od běžné DRP bilance a započítává spotřebu rybožravých predátorů.
- **FP-09 Prioritizace rybích konstant a intervalový výpočet:** Pro druhy ryb ze sjednoceného číselníku `fish_species` systém přednostně použije individuálně zadanou konstantu; pokud není vyplněna, automaticky aplikuje globální rozsah (min–max) a zobrazí intervalovou bilanci.
- **FP-10 Víceleté hospodářské cykly:** Pokud v daném roce neproběhl výlov, systém stav označí a v roce následujícího výlovu kumuluje data z předchozích nevylovených let cyklu.
- **FP-11 Indikátory hospodaření:** Systém vypočítává celkový přírůstek ryb, procento přežití podle hlavních druhů ryb a relativní krmný koeficient (RKK).
- **FP-12 Oddělení detailního a DRP pohledu:** Uživatelé s politikou `drp_aggregate` (např. správce povodí, státní správa, vědecká obec) vidí pouze agregované výsledky DRP bilance a indikátory; detailní tabulky, rozpad dle skupin, výběr sloupců a rozšířený filtr jsou skryty.
- **FP-13 Hromadný Excel import a šablona:** Systém generuje importní `.xlsx` šablonu s rozbalovacími seznamy (DataValidation) napojenými na aktuální číselníky a umožňuje hromadný import bilančních dat s automatickým přepočtem.

### 3.4 Monitoring kvality vody a API
- **FP-14 Správa monitorovacích profilů a sdílení:** Uživatelé mohou zakládat profily typu *MMS*, *rybník* a *řeka* a řízeně je sdílet s dalšími subjekty ke čtení naměřených dat.
- **FP-15 Evidence, vizualizace a export měření:** Systém ukládá časové řady měření, zobrazuje je v grafech (Dashboard i detail rybníka) a umožňuje export pro oprávněné role.
- **FP-16 Automatizovaný příjem dat přes API:** REST koncový bod `/api/import` chráněný HTTP Basic autentizací přijímá a ukládá CSV soubory s naměřenými daty.

### 3.5 Administrace a dohledatelnost
- **FP-17 Jednotný hierarchický číselník:** Centrální správa všech číselníků (subjekty, střediska, bašty, druhy ryb, krmiva, hnojiva, veličiny) včetně podpory typografických indexů u věkových kategorií ryb.
- **FP-18 Auditní stopa a koš (soft-delete):** Změny v klíčových tabulkách a přihlášení se zaznamenávají do `ubli_audit_log`. Mazání entit probíhá měkce (`deleted_at`) s možností obnovení z modulu *Koš*.

---

## 4. Nefunkční požadavky (NFP)

- **NFP-01 Bezpečnost a izolace dat:** Veškeré dotazy nad rybníky a bilancemi procházejí centrálním bezpečnostním filtrem (`applyPondSecurity`); neznámý nebo nepřiřazený rozsah je výchozím způsobem zamítnut (fail-closed `1=0`).
- **NFP-02 Ochrana citlivých hospodářských dat:** Detailní údaje o krmivech, hnojení a výlovech nesmí být zpřístupněny rolím mimo režim `full`.
- **NFP-03 Ochrana proti běžným webovým zranitelnostem:** Použití parametrizovaných SQL dotazů (Dibi), automatické kontextové escapování výstupu (Latte 3) proti XSS, ochrana formulářů a zabezpečené ukládání hesel (`password_hash`).
- **NFP-04 Výkon a škálovatelnost:** Databázové tabulky s vysokým počtem záznamů (`ubli_measurements` > 120 tis. záznamů, `ubli_balance_data` > 5 tis. záznamů) jsou indexovány složenými indexy (`idx_point_time`, `idx_pond_year`, `idx_group_item`), seznamy využívají stránkování a AJAX překreslování.
- **NFP-05 Použitelnost a kompatibilita:** Responzivní webové rozhraní (Bootstrap 5) funkční v moderních prohlížečích (Chrome, Edge, Firefox) bez nutnosti instalace klientského softwaru.
- **NFP-06 Udržovatelnost a přenositelnost:** Oddělení konfigurace prostředí (`config/local.neon` mimo verzování), standardní závislosti spravované přes Composer, podpora statické analýzy (PHPStan).
