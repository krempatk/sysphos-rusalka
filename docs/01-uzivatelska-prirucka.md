# i) Uživatelská příručka (Uživatelský manuál)

**Informační systém RUSALKA (IS Sysphos)** – *Systémová podpora pro vyrovnanou bilanci fosforu v rybničních soustavách*  
**Projekt TA ČR:** SS07010043

---

## 1. Přístup do systému, požadavky a role

### 1.1 Technické požadavky a přístup
- **Adresa aplikace:** `https://sysphos.urbido.cz`
- **Podporované prohlížeče:** aktuální verze Google Chrome, Microsoft Edge nebo Mozilla Firefox (není nutná instalace žádného doplňku).
- **Přístupové údaje:** uživatelské účty zřizuje globální administrátor (Superadmin) nebo lokální správce daného subjektu (*Admin subjektu*).

### 1.2 Přihlášení a správa relace
Přístup do systému je chráněn přihlášením e-mailem a heslem. Na úvodní stránce klikněte na tlačítko **Přihlásit se** a zadejte své přihlašovací údaje.

![Přihlašovací obrazovka](img/01-prihlaseni.png)

- **Platnost relace (timeout):** Přihlášení je nastaveno na **2 hodiny nečinnosti**. Každá aktivita v systému tuto dobu automaticky prodlužuje; po 2 hodinách bez aktivity je uživatel z bezpečnostních důvodů automaticky odhlášen.
- **Hlavička aplikace:** V pravé horní části lišty je zobrazeno jméno přihlášeného uživatele, jeho přiřazené role a ikona pro bezpečné odhlášení. V titulku záložky prohlížeče se zobrazuje zkratka role (např. `[RYB]`, `[SP]`, `[SS]`, `[VO]`, `[AS]`, `[SA]`, `[DEV]`).

### 1.3 Uživatelské role a rozsah oprávnění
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

## 2. Dashboard (Nástěnka – mapa a analytika)

Po přihlášení se otevře hlavní přehled **Nástěnka (Dashboard)**, který spojuje mapový pohled na rybniční soustavy, legendu monitorovacích profilů a analytické widgety.

![Dashboard – mapa a legenda](img/02-dashboard.png)

- **Interaktivní mapa:** Zobrazuje aktivní rybníky a monitorovací profily (*MMS*, *Rybník*, *Řeka*) v gesci přihlášeného uživatele. Kliknutím na objekt v mapě zobrazíte základní přehled a přejdete do detailu.
- **Konfigurace widgetů:** Tlačítkem **Widgety** v pravém horním rohu lze zapínat/vypínat jednotlivé analytické bloky a uspořádat si nástěnku podle potřeby (rozložení se ukládá k uživatelskému účtu).
- **Analytické grafy:** Zobrazují časové řady kvality vody s interaktivními popisky nejbližšího datového bodu (datum a hodnota) a možností exportu dat pro role s oprávněním *Export dat*.

---

## 3. Modul Rybníky

Modul **Rybníky** slouží k evidenci, filtrování a správě pasportních údajů jednotlivých rybníků.

![Seznam rybníků](img/03-rybniky.png)

### 3.1 Vyhledávání a orientace v seznamu
- Tlačítkem **Filtrovat** otevřete vyhledávání podle názvu, hospodařícího subjektu, střediska, bašty, ORP, kraje nebo správce povodí.
- Tlačítkem **Sloupce** lze zvolit, které atributy se zobrazují v tabulce (nastavení se ukládá k účtu).
- Tlačítkem **Mapa** přepnete seznam na mapový pohled.
- Řádky tabulky podporují otevření v nové záložce pomocí prostředního tlačítka myši, `Ctrl + klik` nebo kontextové nabídky pravého tlačítka.

### 3.2 Postup: Úprava pasportu rybníka a nahrání dokumentu
1. V seznamu rybníků klikněte na vybraný rybník (nebo na **+ Přidat** pro založení nového rybníka).
2. V kartě rybníka zkontrolujte nebo upravte pasportní údaje (vodní a katastrální plocha [ha], objemy nadržení [m³], nadmořské výšky, číslo hydrologického pořadí, organizační zařazení a GPS souřadnice).
3. Změny uložte tlačítkem **Uložit**.
4. V dolní části karty (případně na záložce dokumentů / monitoringu) můžete:
   - **nahrát přílohu/dokument** (vyberte typ dokumentu, soubor z počítače a potvrďte nahrání),
   - **prohlédnout indikátory eutrofizace a naměřená data** z navázaných monitorovacích profilů.

![Detail rybníka](img/08-rybnik-detail.png)

---

## 4. Modul Rybníkář (Bilance fosforu a indikátory hospodaření)

Modul **Rybníkář** slouží k evidenci rybníkářského hospodaření a automatickému výpočtu roční i víceleté bilance celkového fosforu ($P_{\text{celk}}$).

![Modul Rybníkář – bilance fosforu](img/04-rybnikar-bilance.png)

### 4.1 Výběr roku a filtrování
- V horní liště zvolte **rok bilance** (výchozí je předchozí kalendářní rok).
- Tlačítkem **Filtrovat** otevřete **Základní filtr** (*Rybník, Hospodařící subjekt, Středisko, Bašta*).
- Role s režimem `full` mají k dispozici také rozbalovací **Rozšířený filtr** podle jednotlivých bilančních položek a výběr zobrazovaných skupin přes tlačítko **Sloupce**.

### 4.2 Čtení přehledové karty rybníka
1. **Indikátory hospodaření:**
   - **Přírůstek** [kg/rok a kg/ha] – celkový produkční přírůstek ryb.
   - **RKK** – relativní krmný koeficient (včetně celkové hmotnosti započtených krmiv).
   - **Přežití dle druhů** [%] – procento přežití podle hlavních druhů ryb (Kapr, Lín, Sumec, Candát aj.).
2. **Bilanční přehled pro DRP – fosfor ($P_{\text{celk}}$):**
   - **Vstupy $P_{\text{celk}}$** (kg/rok a kg/ha) – součet přikrmování, hnojení, obsádky a ostatních vstupů.
   - **Hospodářské výstupy $P_{\text{celk}}$** (kg/rok a kg/ha) – výlov, úhyn, odchyt a rybožraví predátoři.
   - **Výsledná bilance $\Delta P_{\text{celk}}$** ($\text{Vstupy} - \text{Výstupy}$) – záporná hodnota (zeleně) značí čistý odběr fosforu z rybníka, kladná jeho přebytek.
   - **Odtěžení bahna $P_{\text{celk}}$** – zobrazuje se samostatně v oddělené kartě, pokud bylo bahno v daném roce odtěženo.
3. **Víceletý hospodářský cyklus:**
   - Rybník bez výlovu v daném roce je označen štítkem **Bez výlovu v roce YYYY**.
   - V roce výlovu po předchozích nevylovených letech systém automaticky nakumuluje vstupy z celého cyklu a zobrazí štítek **Víceletý cyklus (YYYY – YYYY)**.
4. **Rozpad dle skupin a Detailní data** *(pouze pro role s režimem `full`; v režimu `drp_aggregate` skryto)*:
   - Tabulky *Vstupy dle skupin* a *Výstupy dle skupin* ukazují souhrn hmotností/objemů a $P_{\text{celk}}$.
   - Tlačítko **Detailní data** v pravém horním rohu karty rozbalí podrobný výpis zadaných položek s odkazem na jejich editaci.

### 4.3 Postup: Ruční zadání nebo úprava bilance rybníka
1. V modulu **Rybníkář** zvolte požadovaný rok a u vybraného rybníka rozbalte **Detailní data** → klikněte na **Upravit bilanci**.
2. Formulář je rozdělen na moduly (*Vstupy*, *Výstupy*, *Doplňkové*) a jednotlivé skupiny (*Obsádka*, *Přikrmování*, *Hnojení*, *Výlov*, *Bahno*, *Rybožraví predátoři* aj.).
3. V každé skupině vyberte druh (ryby, krmiva, hnojiva) a zadejte hmotnost/objem/počet. Tlačítkem pro přidání řádku lze vložit více položek v rámci téže skupiny.
4. Klikněte na **Uložit** – systém automaticky přepočítá hodnoty $P_{\text{celk}}$ i indikátory hospodaření.

![Detailní data bilance rybníka](img/09-bilance-editace.png)

### 4.4 Postup: Hromadný import bilance z Excelu (`.xlsx`)
1. V horní liště modulu **Rybníkář** klikněte na **Import**.
2. Nejprve stáhněte aktuální **Excel šablonu** (`.xlsx`). Šablona obsahuje skrytý list *Číselníky* a připravené rozbalovací seznamy (dropdowny) pro výběr rybníků, druhů ryb, krmiv a hnojiv.
3. Vyplňte řádky v šabloně a soubor uložte.
4. V dialogu **Import** vyberte vyplněný `.xlsx` soubor a potvrďte nahrání.
5. Po importu zkontrolujte výsledek; při dodatečné změně bilančních konstant nebo plochy rybníka můžete kdykoli spustit hromadný přepočet tlačítkem **Přepočítat**.

---

## 5. Modul Monitoring a měřicí profily

Systém eviduje monitorovací profily typu **MMS** (mobilní monitorovací stanice), **Rybník** a **Řeka** včetně časových řad naměřených veličin.

![Detail monitorovacího profilu](img/05-monitoring-profily.png)

### 5.1 Postup: Založení a sdílení monitorovacího profilu
1. V horním menu přejděte na **Monitoring → Monitorovací profily** a klikněte na **+ Přidat** (nebo otevřete existující profil).
2. Vyplňte **Název profilu**, vyberte **Typ profilu** (*MMS*, *Rybník*, *Řeka*), zadejte **GPS souřadnice** a případnou vazbu na rybník.
3. Chcete-li naměřená data zpřístupnit ke čtení dalším subjektům, vyberte je v poli **Sdílení profilu s dalšími subjekty**. Sdílené subjekty mohou měření pouze prohlížet, nikoli upravovat.
4. Změny uložte tlačítkem **Uložit**. Přehled naměřených hodnot zobrazíte tlačítkem **Přehled naměřených dat**.

---

## 6. Administrace systému

Přístup do menu **Admin** mají role s příslušným oprávněním (*Admin subjektu* pro lokální správu, *Superadmin* / *Vývojář* pro globální správu):

- **Číselníky:** Správa centrálních hierarchických číselníků – hospodařící subjekty, střediska, bašty, ORP, kraje, správci povodí, druhy ryb (`fish_species`), krmiva, hnojiva, měřicí veličiny a struktura bilance.
- **Bilanční konstanty:** Nastavení obsahu $P_{\text{celk}}$ [g/kg] pro krmiva, hnojiva, bahno, predátory i jednotlivé druhy ryb. V horní části lze nastavit **Globální rozsah fosforu pro ryby (Min – Max)**, který se automaticky použije jako záložní interval pro druhy bez vyplněné individuální konstanty.

![Bilanční konstanty](img/06-bilancni-konstanty.png)

- **Role a oprávnění:** Konfigurace modulových oprávnění a datových politik (`ponds`, `balance_detail`, `monitoring`, `contacts`), včetně exportu kompletní matice oprávnění do Excelu tlačítkem **Export Excel**.

![Správa rolí a oprávnění](img/07-role-opravneni.png)

- **Uživatelé / Kontakty:** Zakládání účtů, přiřazení rolí a vazba na subjekt.
- **Auditní log:** Historie klíčových změn (`INSERT`, `UPDATE`, `DELETE`, `LOGIN`) včetně původních a nových hodnot.
- **Koš:** Obnovení omylem smazaných záznamů (rybníky, profily, dokumenty, číselníky, uživatelé) nebo jejich trvalé odstranění.

---

## 7. Časté dotazy a řešení problémů (FAQ)

| Situace / Dotaz | Vysvětlení a řešení |
| :--- | :--- |
| **V modulu Rybníkář nevidím tlačítko *Detailní data*, *Sloupce* ani rozpad dle skupin.** | Vaše role má nastaven režim **Agregovaná DRP bilance (`drp_aggregate`)** – např. *Správce povodí*, *Státní správa* nebo *Vědecká obec*. Detailní hospodářská data jsou vyhrazena hospodařícímu subjektu a administrátorům. |
| **U fosforu ($P_{\text{celk}}$) se zobrazuje rozsah (např. `20,00 – 32,80 kg`) místo jednoho čísla.** | U jednoho nebo více druhů ryb použitých v bilanci není vyplněna individuální konstanta v *Admin → Bilanční konstanty*. Systém proto automaticky dopočítal interval podle globálního rozsahu (Min–Max). Jakmile doplníte přesnou konstantu u druhu ryby, přepne se výpočet na přesnou hodnotu. |
| **U rybníka svítí štítek *Bez výlovu* nebo *Víceletý cyklus*.** | Rybník nebyl v daném roce vyloven (jde o víceletou obsádku). V roce následujícího výlovu systém automaticky sečte vstupy ze všech předchozích nevylovených let cyklu, aby výsledná bilance a indikátory odpovídaly reálnému hospodaření. |
| **Systém mě po delší pauze automaticky odhlásil.** | Z bezpečnostních důvodů vyprší přihlášení po **2 hodinách nečinnosti**. Stačí se znovu přihlásit. |
| **Omylem jsem smazal rybník, profil nebo dokument.** | Mazání v systému je měkké (soft-delete). Administrátor může záznam obnovit v menu **Admin → Koš**. |
| **Po změně bilanční konstanty se hodnota u starších bilancí nezměnila.** | V modulu **Rybníkář** vyberte příslušný rok a klikněte v horní liště na **Přepočítat**. |
