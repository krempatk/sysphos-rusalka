# Walkthrough: Uživatelské skupiny, oprávnění (RBAC), Scopes a mazání dat

Tento dokument shrnuje kompletní architekturu diferencovaného přístupu k datům, konfigurace rolí, multi-tenancy a kontrolních mechanizmů v informačním systému **Rusalka** (Nette PHP + Dibi + MySQL).

---

## 1. Architektura a principy konfigurace rolí

1. **Žádné výjimky v kódu (Zero Hardcoding)**:
   - Chování aplikace není vázáno na názvy rolí ani pevná ID.
   - Vše je řízeno **Oprávněními** (číselná ID operací) a **Rozsahy dat (Scopes)** v JSON poli `access_policies` tabulky `ubli_roles`.
2. **Přísné oddělení Oprávnění a Rozsahu dat**:
   - **Oprávnění (Co smí uživatel dělat)**: Číst, Vytvářet / Editovat, Mazat, Exportovat.
   - **Rozsah dat (Nad jakými daty to smí dělat)**:
     - `ponds`: `all` (všechny rybníky v IS) vs. `subject` (pouze rybníky v gesci domovského subjektu).
     - `balance_detail`: `full` (kompletní hospodářské bilance, receptury, ukazatele) vs. `drp_aggregate` (pouze agregovaný fosfor $P_{celk}$).
     - `monitoring`: `all` (všechny profily a měření v IS) vs. `subject` (pouze profily v gesci subjektu).
     - `contacts`: `all` (globální správa všech uživatelů) vs. `subject` (lokální správa uživatelů domovského subjektu).
3. **Pravidla mazání dat (Kdo smí mazat)**:
   - Mazání je vždy **Soft Delete** (`deleted_at = NOW()`), žádná data se neodstraňují nevratně.
   - Každá operace mazání se automaticky propíše do auditní tabulky `ubli_audit_log`.
   - **Globální mazání**: Programátor smí mazat cokoliv v IS.
   - **Správa systému**: Superadmin smí mazat v administraci (uživatele, číselníky).
   - **Tenant mazání (Admin subjektu)**: Má oprávnění mazat své lokální záznamy (profily `16`, měření `6`, bilance `13`, uživatele `9`), ale je striktně omezen rozsahem `scope: subject`. Nemůže smazat profil ani uživatele cizího subjektu.
   - **Běžný personál (Rybář)**: Může upravovat a mazat provozní záznamy bilancí (`13`) a měření (`6`) svého subjektu, ale nesmí mazat monitorovací stanice/profily ani uživatele.

---

## 2. Přehledná matice nastavení rolí

| Role | Rybníky (`ponds`) | Bilance (`balance_detail`) | Monitoring (`monitoring`) | Administrace (`contacts`) | Práva mazání (Delete) |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **Programátor / Vývojář** | `all` | `full` | `all` | `all` | **Vše** (Rybníky, bilance, měření, profily, administrace) |
| **Superadmin** | `all` | `full` (RO) | `all` | `all` | **Administrace** (Uživatelé, číselníky, konstanty) |
| **Admin subjektu** | `subject` | `full` | `subject` | `subject` | **Vlastní subjekt** (Bilance, měření, profily subjektu, uživatelé subjektu) |
| **Rybář / Rybníkář** | `subject` | `full` | `subject` | `subject` | **Provozní data** (Záznamy bilance a měření vlastního subjektu) |
| **Správce povodí** | `subject` | `full` | `subject` | `subject` | **Profily povodí** (Monitorovací profily vlastního subjektu) |
| **Státní správa / samospráva** | `all` | `drp_aggregate` | `all` | `subject` | **Bez práva mazat** |
| **Vědecká obec** | `all` | `drp_aggregate` | `all` | `subject` | **Bez práva mazat** |
| **Čtení** | `all` | `drp_aggregate` | `all` | `subject` | **Bez práva mazat** |

---

## 3. Zjednodušené rozhraní editace role (`Role/edit.latte`)

Původní nepřehledná tabulka s 15 sloupci a záplavou tlačítek byla kompletně nahrazena čistým, vzdušným designem **v jedné ucelené kartě**:
- **Záhlaví karty**: Název role, přehledný štítek s celkovým počtem aktivních oprávnění (`X / Y aktivních`) a tlačítko Uložit.
- **Seskupené datové rozsahy (Scopes)**: Umístěny přímo pod názvem role ve dvou sloupcích (`col-xl-6 col-12`), což výrazně zkracuje výšku stránky:
  1. *Rozsah přístupu k rybníkům*: `Všechny rybníky v celém IS` / `Pouze rybníky v gesci subjektu`
  2. *Režim hospodářských dat*: `Plná hospodářská data` / `Pouze agregovaná DRP bilance`
  3. *Rozsah profilů a měření*: `Všechny profily a měření v celém IS` / `Pouze profily v gesci subjektu`
  4. *Rozsah uživatelů a administrace*: `Všichni uživatelé v celém IS (globální správa)` / `Pouze uživatelé v gesci subjektu (lokální správa)`
- **4 modulární sekce oprávnění uvnitř karty**:
  - Každý modul (Rybníky, Rybníkář, Monitoring, Administrace) má záhlaví s ikonou a počítadlem aktivních položek.
  - Přepínače oprávnění jsou organizovány ve dvou sloupcích (`col-md-6 col-12`).

---

## 4. Testovací manuál krok za krokem

### Test 1: Úprava a ověření konfigurace rolí
1. Přihlaste se jako Programátor a otevřete **Admin > Role** (`/role`).
2. Klikněte na roli **Admin subjektu** (`/role/edit/4`).
3. Zkontrolujte, že rozhraní obsahuje pouze čisté přepínače a 4 výběry rozsahů:
   - Rozsah přístupu k rybníkům: *Pouze rybníky v gesci subjektu*
   - Režim hospodářských dat: *Plná hospodářská data*
   - Rozsah profilů a měření: *Pouze profily v gesci subjektu*
   - Rozsah uživatelů a administrace: *Pouze uživatelé v gesci subjektu (lokální správa)*
   - Oprávnění k mazání: *Mazat monitorovací profily (16)*, *Mazat v administraci (9)* a *Mazat záznamy v bilancích (13)* jsou zapnuta.

### Test 2: Mazání profilů v gesci subjektu (Admin subjektu)
1. Přihlaste se jako uživatel s rolí **Admin subjektu** (např. přiřazený k subjektu *Rybaření Třeboň*).
2. Přejděte na **Admin > Monitorovací profily** (`/measurement-point`).
3. V seznamu vidíte pouze profily vašeho subjektu.
4. Označte profil vašeho subjektu a zvolte smazat:
   - Operace proběhne úspěšně a profil je přesunut do koše (`deleted_at` nastaven).
   - V tabulce `ubli_audit_log` přibude záznam s akcí `DELETE` a ID vašeho uživatele.
5. Zkuste poslat požadavek na smazání profilu cizího subjektu &ndash; aplikace operaci odmítne s chybovým hlášením o nedostatku oprávnění.

### Test 3: Správa uživatelů a zákaz eskalace práv
1. Jako **Admin subjektu** přejděte na **Admin > Kontakty** (`/contact`).
2. V tabulce se zobrazují pouze uživatelé vašeho subjektu.
3. Klikněte na *Přidat kontakt*:
   - Subjekt je pevně předvyplněn a nelze vybrat cizí.
   - V nabídce rolí se nabízejí **pouze role s lokálním rozsahem** (Admin subjektu, Rybář, Správce povodí). Role Superadmin nebo Programátor v nabídce nejsou.
4. Zkuste označit a smazat uživatele svého subjektu: smazání proběhne v pořádku.

### Test 4: Zobrazení a DRP režim (Státní správa)
1. Přihlaste se s rolí **Státní správa / samospráva** (`/balance`).
2. V modulu **Rybníkář**:
   - Blok citlivých ukazatelů (RKK, přírůstky) je skryt.
   - Zobrazuje se pouze **Bilanční přehled pro DRP – Fosfor ($P_{celk}$)**.
   - Názvy krmiv jsou anonymizovány na *„Krmná směs“*.
   - Mazací tlačítka nejsou dostupná.
3. V modulu **Monitoring**:
   - Státní správa vidí profily a měření napříč celým IS (`monitoring: all`), ale nemá oprávnění je mazat.

### Test 5: Auditní stopa v databázi
1. Zkontrolujte tabulku `ubli_audit_log`:
```sql
SELECT `id`, `user_id`, `subject_id`, `action`, `entity_table`, `entity_id`, `created_at`
FROM `ubli_audit_log`
ORDER BY `id` DESC
LIMIT 5;
```
Každá změna a smazání obsahuje přesný JSON diff původních a nových hodnot a je dohledatelná.
