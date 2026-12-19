# i) Uživatelská příručka (Uživatelský manuál)

**Informační systém RUSALKA (IS Sysphos)** – *Systémová podpora pro vyrovnanou bilanci fosforu v rybničních soustavách*  
**Projekt TA ČR:** SS07010043

---

## 1. Přihlášení a základní orientace

### 1.1 Přihlášení do systému
Přístup do systému je chráněn přihlášením e-mailem a heslem. Na úvodní stránce klikněte na tlačítko **Přihlásit** a zadejte své přihlašovací údaje.

![Přihlašovací obrazovka](img/01-prihlaseni.png)

- **Platnost relace (timeout):** Přihlášení je nastaveno na **2 hodiny nečinnosti**. Každá aktivita v systému tuto dobu automaticky prodlužuje; po 2 hodinách bez aktivity je uživatel z bezpečnostních důvodů automaticky odhlášen.
- **Hlavička aplikace:** V pravé horní části lišty je zobrazeno jméno přihlášeného uživatele, jeho přiřazené role a odkaz pro bezpečné odhlášení. V titulku záložky prohlížeče se zobrazuje zkratka role (např. `[RYB]`, `[SP]`, `[SS]`, `[VO]`, `[SA]`, `[DEV]`).

### 1.2 Uživatelské role a co v systému vidí
Systém rozlišuje 8 uživatelských rolí, které určují dostupné moduly, rozsah viditelných rybníků i detailnost hospodářských dat:

| Role | Zkratka | Rozsah rybníků | Hospodářská data (Rybníkář) | Typické využití |
| :--- | :---: | :--- | :--- | :--- |
| **Rybář / Rybníkář** | `RYB` | Pouze vlastní subjekt | Plná data (čtení, editace, import) | Evidence hospodaření, bilance a měření vlastních rybníků |
| **Admin subjektu** | `AS` | Pouze vlastní subjekt | Plná data (vč. správy uživatelů subjektu) | Lokální správa rybníků, bilancí a uživatelů podniku |
| **Správce povodí** | `SP` | Rybníky v povodí / na tocích | Pouze agregovaná DRP bilance (čtení) | Sledování vlivu rybníků v povodí a správa monitoringu |
| **Státní správa / samospráva** | `SS` | Všechny rybníky | Pouze agregovaná DRP bilance (čtení) | Podklady pro vodoprávní řízení a krajský/ORP přehled |
| **Vědecká obec** | `VO` | Všechny rybníky | Pouze agregovaná DRP bilance (čtení) | Analýza dat, export měření a výzkum eutrofizace |
| **Čtení** | `ČT` | Všechny rybníky | Pouze agregovaná DRP bilance (čtení) | Pouze náhled na data bez možnosti úprav |
| **Superadmin** | `SA` | Všechny rybníky | Plná data + globální administrace | Správa systému, číselníků, konstant a rolí |
| **Programátor / Vývojář** | `DEV` | Všechny rybníky | Plná data + plná administrace | Vývoj a technická správa systému |

---

## 2. Dashboard (Mapa a analytika)

Po přihlášení se otevře hlavní přehled **Dashboard**, který spojuje mapový pohled na rybniční soustavy a interaktivní analytické grafy.

![Dashboard – mapa a analytika](img/02-dashboard.png)

- **Interaktivní mapa:** Zobrazuje aktivní rybníky v gesci uživatele (podle přiřazené role a subjektu). Kliknutím na rybník v mapě nebo jeho výběrem v rozbalovacím seznamu se přiblíží lokalita a zobrazí dostupné vrstvy a ukazatele kvality vody.
- **Časová osa a legenda:** Umožňuje procházet historický vývoj vybraných parametrů z externího mapového/satelitního rozhraní.
- **Analytické grafy:** Zobrazují časové řady naměřených hodnot kvality vody s interaktivními popisky (tooltip zobrazuje nejbližší datový bod s datem a hodnotou) a možností exportu dat (pro role s oprávněním *Export dat*).

---

## 3. Modul Rybníky

Modul **Rybníky** slouží k evidenci a vyhledávání pasportních údajů jednotlivých rybníků.

![Seznam rybníků](img/03-rybniky.png)

- **Seznam a filtrování:** Rybníky lze filtrovat podle názvu, hospodařícího subjektu, střediska, bašty, ORP, kraje nebo správce povodí. Řádky v tabulkách podporují i otevření v nové záložce (prostřední tlačítko myši, `Ctrl + klik` nebo pravé tlačítko).
- **Detail / Editace rybníka:** Obsahuje katastrální a hydrologické parametry (vodní a katastrální plocha [ha], objem stálého a maximálního nadržení [m³], nadmořské výšky, číslo hydrologického pořadí, způsob využití, vodní režim, chráněné území, GPS souřadnice).
- **Navázané dokumenty a monitoring:** Přímo v kartě rybníka lze spravovat přiložené dokumenty (např. manipulační řády, povolení) a prohlížet indikátory eutrofizace a naměřené hodnoty ze souvisejících monitorovacích profilů.

---

## 4. Modul Rybníkář (Bilance fosforu a indikátory hospodaření)

Modul **Rybníkář** je klíčovým nástrojem pro evidenci rybníkářského hospodaření a výpočet roční či víceleté bilance celkového fosforu ($P_{\text{celk}}$).

![Modul Rybníkář – bilance fosforu](img/04-rybnikar-bilance.png)

### 4.1 Výběr roku a filtrování
- V horní liště zvolte **rok bilance** (výchozí je předchozí kalendářní rok).
- Tlačítkem **Filtrovat** otevřete **Základní filtr** (*Rybník, Hospodařící subjekt, Středisko, Bašta*). Uživatelé s plným přístupem mají k dispozici také rozbalovací **Rozšířený filtr** podle konkrétních bilančních položek a výběr zobrazovaných skupin přes tlačítko **Sloupce**.

### 4.2 Přehledové karty rybníka
U každého rybníka se zobrazují:
1. **Bilance fosforu ($P_{\text{celk}}$ / DRP):**
   - **Vstupy $P_{\text{celk}}$** (kg/rok a kg/ha/rok) – součet přikrmování, hnojení, obsádky a ostatních vstupů.
   - **Výstupy $P_{\text{celk}}$** (kg/rok a kg/ha/rok) – výlov ryb a rybožraví predátoři.
   - **Výsledná bilance** ($\text{Vstupy} - \text{Výstupy}$) – kladná hodnota značí přebytek fosforu, záporná odběr.
   - **Odtěžení bahna $P_{\text{celk}}$** – zobrazeno odděleně od běžné DRP bilance, pokud bylo bahno v daném roce odtěženo.
   - Pokud pro některé druhy ryb není vyplněna individuální konstanta, zobrazuje se kromě bodové hodnoty také **interval (min–max)** odvozený z globálního rozsahu rybích konstant.
2. **Víceletý hospodářský cyklus:**
   - Pokud rybník v daném roce neměl výlov, zobrazí se štítek **Bez výlovu v roce YYYY**.
   - V roce výlovu, kterému předcházely roky bez výlovu, systém automaticky nakumuluje vstupy z celého cyklu a označí kartu štítkem **Víceletý cyklus**.
3. **Indikátory hospodaření:**
   - Celkový přírůstek ryb [kg/rok, kg/ha], procento přežití podle hlavních druhů ryb a relativní krmný koeficient (RKK) pro obiloviny a krmné směsi.
4. **Rozpad dle skupin a Detailní data** *(pouze pro role s režimem `full`, skryto v režimu `drp_aggregate`)*:
   - Přehled hmotností/objemů a $P_{\text{celk}}$ za jednotlivé skupiny vstupů a výstupů.
   - Tlačítko **Detailní data** rozbalí jednotlivé řádky zadaných položek s možností přechodu na editaci.

### 4.3 Zadávání dat a hromadný import z Excelu
- **Ruční editace:** Na kartě rybníka klikněte na úpravu bilance pro daný rok. Formulář umožňuje přidávat libovolný počet řádků v každé skupině (např. více druhů ryb v obsádce a výlovu, různé druhy krmiv).
- **Hromadný Excel import (`.xlsx`):** Tlačítkem importu lze nejprve stáhnout připravenou **Excel šablonu** (obsahuje skrytý list *Číselníky* a rozbalovací seznamy pro validaci vstupů) a po jejím vyplnění data hromadně nahrát do systému.
- **Přepočítat:** Tlačítko **Přepočítat** v horní liště hromadně aktualizuje vypočtené hodnoty $P_{\text{celk}}$ při změně bilančních konstant nebo plochy rybníka.

---

## 5. Modul Monitoring a měřicí profily

Systém umožňuje sledovat fyzikálně-chemické a biologické parametry vody na rybnících, přítocích/odtocích i na tocích.

![Monitorovací profily](img/05-monitoring-profily.png)

- **Monitorovací profily:** Každý profil má název, typ (*MMS*, *rybník*, *řeka*), GPS souřadnice, případnou vazbu na rybník a přiřazeného vlastníka (subjekt).
- **Sdílení profilů:** Vlastník profilu může v detailu profilu nastavit **sdílené subjekty** (`shared_subjects`), čímž zpřístupní naměřená data ke čtení dalším oprávněným subjektům bez ztráty kontroly nad editací.
- **Měření:** Data lze vkládat ručně v modulu *Měření*, nebo automaticky přes zabezpečené REST API (`api/import`).

---

## 6. Administrace systému

Přístup do menu **Administrace** mají role s příslušným oprávněním (Admin subjektu vidí lokální správu, Superadmin / Vývojář globální):

- **Číselníky:** Správa hierarchických číselníků systému – hospodařící subjekty, střediska, bašty, ORP, kraje, správci povodí, druhy ryb (`fish_species`), krmiva, hnojiva, měřicí veličiny a struktura bilance.
- **Bilanční konstanty:** Nastavení obsahu celkového fosforu $P_{\text{celk}}$ [g/kg] pro krmiva, hnojiva, bahno, predátory i jednotlivé druhy ryb. Pro ryby lze nastavit také **globální rozsah (min–max)**, který se automaticky použije jako záložní hodnota pro druhy bez vyplněné individuální konstanty.

![Bilanční konstanty](img/06-bilancni-konstanty.png)

- **Role a oprávnění:** Konfigurace modulových oprávnění (čtení/editace/mazání) a přístupových rozsahů (`access_policies`), včetně **exportu kompletní matice oprávnění do Excelu**.

![Správa rolí a oprávnění](img/07-role-opravneni.png)

- **Uživatelé / Kontakty:** Správa uživatelských účtů, přiřazení rolí a vazby na subjekt.
- **Auditní log:** Záznam všech důležitých změn a událostí v systému (`INSERT`, `UPDATE`, `DELETE`, `LOGIN`) včetně původních a nových hodnot.
- **Koš:** Obnovení nebo trvalé odstranění měkce smazaných záznamů (rybníky, profily, dokumenty, číselníky, uživatelé).
