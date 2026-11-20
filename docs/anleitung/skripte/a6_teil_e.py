"""Aufnahmen Teil 6: Dateien in Seiten (Entwurf 44): Dateidialog, Download-Block, Knopf mit Datei, Material "Dateien",
Vorschau neben dem Editor, Detailfeld, Bestätigung "Das wird noch verwendet", Meldung beim Veröffentlichen.
Voraussetzung: a1 bis a3 sind gelaufen (Seite "Über uns" mit Nummer 1, Preisliste-Beispiel.pdf öffentlich in Medien)."""
import sys; sys.path.insert(0, "/arbeit")
from shotlib import *
with sync_playwright() as p:
    b, ctx, pg = start(p)
    pg.goto(BASE + "/admin/seiten/1")
    # Datei-Block: der Dateidialog öffnet sich beim Einfügen von selbst
    pg.locator(".epalcard[data-type=download]").click(); pg.locator(".binsbtn").last.click()
    pg.wait_for_selector("dialog.picker .ptile, dialog.picker .pn"); pg.wait_for_timeout(1200)
    pg.locator("dialog.picker").screenshot(path=str(SHOTS / "t_datei_dialog.png"))
    pg.locator("dialog.picker .pn").first.click(); pg.wait_for_timeout(600)
    pg.locator("#page-editor input:not([type=checkbox]):not([type=search])").last.fill("Preisliste 2027") if False else None
    # Knopf mit Datei
    pg.locator(".epalcard[data-type=button]").click(); pg.locator(".binsbtn").last.click(); pg.wait_for_timeout(500)
    pg.get_by_role("button", name="Datei aus Medien").last.click()
    pg.wait_for_selector("dialog.picker .pn"); pg.locator("dialog.picker .pn").first.click(); pg.wait_for_timeout(600)
    blocks = pg.locator("#page-editor .blist > *")
    n = blocks.count(); print("blocks", n)
    pg.get_by_role("button", name="Nur speichern (noch nicht online)").click(); pg.wait_for_load_state()
    pg.goto(BASE + "/admin/seiten/1"); pg.wait_for_timeout(800)
    # Material, Reiter Dateien
    pg.get_by_role("tab", name="Dateien").click(); pg.wait_for_timeout(1500)
    shot(pg, "t_material_dateien", full=True)
    # Vorschau neben dem Editor
    pg.get_by_role("button", name="Vorschau neben dem Editor").click(); pg.wait_for_timeout(3500)
    pg.screenshot(path=str(SHOTS / "t_vorschau_live.png"))
    # Medien: Spalte "in N Seiten", Detailfeld
    pg.goto(BASE + "/admin/medien"); shot(pg, "t_medien_dateien", full=True)
    pg.goto(BASE + "/admin/medien?detail=d1")
    pg.wait_for_selector("#mdetail"); pg.wait_for_timeout(600)
    pg.locator("#mdetail").screenshot(path=str(SHOTS / "t_medien_detail.png"))
    # Wieder privat: Bestätigung
    pg.goto(BASE + "/admin/medien")
    pg.get_by_role("button", name="Wieder privat").first.click(); pg.wait_for_load_state()
    shot(pg, "t_medien_verwendet", full=True)
    pg.get_by_role("button", name="Trotzdem ausführen").click(); pg.wait_for_load_state()
    pg.goto(BASE + "/admin/veroeffentlichen"); shot(pg, "t_veroeff_datei_fehlt", full=True)
    # Zurück in den Ausgangszustand
    pg.goto(BASE + "/admin/medien"); pg.get_by_role("button", name="Öffentlich schalten").first.click(); pg.wait_for_load_state()
    save_state(ctx); b.close()
