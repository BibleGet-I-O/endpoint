"""Tests for notes_cei2008.py, on synthetic pages and rows only (no CEI 2008 text).

Run: python3 -m unittest scripts/test_notes_cei2008.py
"""
import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
import notes_cei2008 as nc  # noqa: E402


def note(nid, label, body):
    return (f'<span data-notes-id="{nid}" class="footer_notes" id="footer_notes_{nid}">\n'
            f'<div class="usfm_note mb-1 mb-nope note-id-{nid} is-cross-0">\n'
            f'<span class="note-verse-identificative">{label}</span>\n        {body}\n</div>\n</span>\n')


def link(book, sel, text, part="at"):
    return (f'<a title="vai a {text}" href="/CEI2008/{part}/{book}/{sel.split(",")[0]}/?sel={sel}" target="_self" '
            f'data-target="x1">{text}</a><span class="verses target hide-if-no-js" id="x1" ></span>')


def hidden(*parts):
    """A group of the site's labels, each part a commented-out link (book, sel, text) or a visible string."""
    out = []
    for p in parts:
        out.append(p if isinstance(p, str) else
                   f'<!--UIBHL Inizio="X_1_1"--><!--note_verses_label--><!-- {link(*p)} --><!--/UIBHL-->')
    return '<!--UIBHG Tipo="BG"-->  ' + "".join(out) + "<!--/UIBHG-->"


def hidden_number(code, number):
    """A commented-out number with no link: the site's label for "v. 27", "cc. 23-27"."""
    return f'<!--UIBHL Inizio="{code}"--><!--note_verses_label--><!-- {number} --><!--/UIBHL-->'


def spans(n):
    return [(r[0], r[1], n.body[r[2]:r[3]]) for r in n.refs]


ROWS = [(1, 1, v, "", "") for v in range(1, 32)] + [(1, 2, v, "", "") for v in range(1, 26)] + [
    (23, 8, v, "", "") for v in range(1, 11)] + [
    (19, 1, 1, "", "HEBREW"), (19, 1, 1, "", "GREEK"), (19, 1, 1, "a", "GREEK"), (19, 1, 2, "", "HEBREW"),
    (22, 40, 4, "", ""), (38, 1, 8, "", ""), (38, 1, 9, "", ""), (64, 1, 24, "", "")]
INDEX = nc.index_rows(ROWS)
# The Nova Vulgata's Sirach 24 runs to verse 47; CEI 2008's to 34.
NV = nc.index_rows([(28, 24, v, "", "") for v in range(1, 48)] + [(28, 24, 1, "b", "")])
CEI_SIR = nc.index_rows([(28, 24, v, "", "") for v in range(1, 35)])


class ParseTest(unittest.TestCase):
    def test_noteLabelBodyAndId(self):
        [n] = nc.parse_page(note(31031, "1,2", "<i>spirito</i>: lett. <em>soffio</em> &egrave; <strong>vento</strong>.<br>Altro."), 1)
        self.assertEqual(n.source_id, "31031")
        self.assertEqual(n.label, "1,2")
        self.assertIsNone(n.title)
        self.assertEqual(n.body, "<i>spirito</i>: lett. <i>soffio</i> è <b>vento</b>.\nAltro.")
        self.assertEqual(n.dropped, [])

    def test_titleIsTheLeadingBold(self):
        [n] = nc.parse_page(note(41218, "1,1-31", "<b>GENEALOGIE</b> (" + link("Gen", "1,1-31", "Gen 1,1-31") + ")<br>Testo."), 1)
        self.assertEqual(n.title, "GENEALOGIE")
        self.assertEqual(n.body, "(Gen 1,1-31)\nTesto.")
        self.assertEqual(n.refs, [("Gen", "1,1-31", 1, 11, None)])

    def test_citationsKeepTheirSpanInCodePointsWithTags(self):
        body = "Cfr. <i>" + link("Sal", "8", "Sal 8") + "</i>; " + link("Pr", "8,22-31", "Pr 8,22-31") + "."
        [n] = nc.parse_page(note(1, "1,1", body), 1)
        self.assertEqual(n.body, "Cfr. <i>Sal 8</i>; Pr 8,22-31.")
        cps = list(n.body)
        self.assertEqual([("".join(cps[s:e])) for _, _, s, e, _ in n.refs], ["Sal 8", "Pr 8,22-31"])

    def test_otherTagsAreDroppedAndReported(self):
        [n] = nc.parse_page(note(2, "1,1", "<p>Uno<sup>1</sup></p><p>Due</p>"), 1)
        self.assertEqual(n.body, "Uno1\nDue")
        self.assertEqual(n.dropped, ["sup"])

    def test_markupCommentsAreDropped(self):
        [n] = nc.parse_page(note(54, "8,11", 'Testo <!--UIBHG Tipo="BG"-->fine<!--/UIBHG--><!--EndFragment-->.'), 29)
        self.assertEqual((n.body, n.refs), ("Testo fine.", []))

    def test_aCitationEndingTheBodyStaysInsideIt(self):
        [n] = nc.parse_page(note(9, "1,1", "Cfr. " + link("Gen", "1,1", "Gen 1,1 ")), 1)
        self.assertEqual(n.body, "Cfr. Gen 1,1")
        self.assertEqual(n.refs, [("Gen", "1,1", 5, 12, None)])

    def test_aNoteOnTwoPagesIsKeptOnce(self):
        notes = nc.collect([(1, note(5, "1,1-2,4a", "A.")), (1, note(5, "1,1-2,4a", "A.")), (1, note(6, "2,5", "B."))])
        self.assertEqual(list(notes), ["5", "6"])


class HiddenLabelsTest(unittest.TestCase):
    """bibbiaedu.it comments out some links: in the text they leave a gap, at a line's start a label's debris."""

    def test_aHiddenCitationInTheTextIsRestored(self):
        body = "Come in " + hidden(("Is", "41,2", "Is 41,2")) + ", e non come " + hidden(("Is", "42,1", "42,1")) + "."
        [n] = nc.parse_page(note(1, "42,19", body), 29)
        self.assertEqual(n.body, "Come in Is 41,2, e non come 42,1.")
        self.assertEqual(spans(n), [("Is", "41,2", "Is 41,2"), ("Is", "42,1", "42,1")])

    def test_aHiddenNumberIsRestoredAsACitationOfTheNotesBook(self):
        body = ("(vedi " + hidden(" v. ", hidden_number("1MAC_15_27", "27")) + "); nei " +
                hidden(" cc. ", hidden_number("CR1_23_1", "23"), "-", hidden_number("CR1_27_34", "27")) + " altro.")
        [n] = nc.parse_page(note(2, "15,6", body), 20)
        self.assertEqual(n.body, "(vedi v. 27); nei cc. 23-27 altro.")
        # A verse of the chapter its label names; a number that is the chapter is the chapter.
        self.assertEqual(spans(n), [("1Mac", "15,27", "27"), ("1Mac", "23", "23"), ("1Mac", "27", "27")])

    def test_aHiddenVerseNumberedLikeItsChapterIsStillAVerse(self):
        # "v. 15" in chapter 15: the printed "v." says verse, whatever the number.
        body = "(vedi " + hidden(" v. ", hidden_number("GEN_15_15", "15")) + ")."
        [n] = nc.parse_page(note(14, "15,1", body), 1)
        self.assertEqual(spans(n), [("Gen", "15,15", "15")])

    def test_theNotesOwnLabelAtTheStartIsDropped(self):
        [n] = nc.parse_page(note(3, "1,28-2,2", hidden(("1Cr", "1,28", "1,28"), "-", ("1Cr", "2,2", "2,2")) +
                                 " <b>Titolo</b>"), 13)
        self.assertEqual((n.title, n.body, n.refs), ("Titolo", "", []))
        [m] = nc.parse_page(note(4, "2,3-55", hidden(("1Cr", "2,3-55", "2,3-55")) + " Testo."), 13)
        self.assertEqual((m.body, m.refs), ("Testo.", []))

    def test_aVerseLetterAfterTheLabelGoesWithIt(self):
        # "4,15" and "a": the label is 4,15a, not the note's own 4,15, so it stays.
        [n] = nc.parse_page(note(11, "4,15", hidden(("Sir", "4,15", "4,15")) + "a Testo."), 28)
        self.assertEqual((n.body, spans(n)), ("4,15a Testo.", [("Sir", "4,15", "4,15a")]))
        label = hidden(("At", "7,55", "7,55"), "-", ("At", "8,1", "8,1"))
        [o] = nc.parse_page(note(13, "7,55-8,1", label + "a Testo."), 51)
        self.assertEqual((o.body, spans(o)), ("7,55-8,1a Testo.", [("At", "7,55", "7,55"), ("At", "8,1", "8,1a")]))
        [m] = nc.parse_page(note(12, "3,17-25", hidden(("Sir", "3,17-25", "3,17-25")) + " <b>Titolo</b> <br>" +
                                 hidden(("Sir", "3,17", "3,17")) + "c-d Testo."), 28)
        self.assertEqual((m.body, spans(m)), ("3,17c-d Testo.", [("Sir", "3,17", "3,17c-d")]))

    def test_anotherLabelAtTheStartIsRestored(self):
        [n] = nc.parse_page(note(5, "8,11", "<b>" + hidden(("Is", "8,11-23", "8,11-23")) + "a Titolo</b>"), 29)
        self.assertEqual(n.title, "8,11-23a Titolo")

    def test_aHiddenLabelAtTheStartOfALaterLineIsRestored(self):
        body = (hidden(("1Re", "9,26-28", "9,26-28")) + " <b>Titolo</b> <br>" + hidden(("1Re", "9,26", "9,26")) +
                " <i>Nome</i>: testo.<br>" + hidden(("1Re", "6,14", "6,14"), "-", ("1Re", "7,1", "7,1")) + " Altro.")
        [n] = nc.parse_page(note(6, "9,26-28", body), 11)
        self.assertEqual(n.title, "Titolo")
        self.assertEqual(n.body, "9,26 <i>Nome</i>: testo.\n6,14-7,1 Altro.")
        self.assertEqual(spans(n), [("1Re", "9,26", "9,26"), ("1Re", "6,14", "6,14"), ("1Re", "7,1", "7,1")])

    def test_aRangesEndAtTheStartOfALineTakesTheNotesFirstVerse(self):
        # The site prints "-9,44" where the range starts at the note's verse, and nothing else of it.
        body = ("<b>TITOLO</b> (<strong>" + link("1Cr", "1,1", "1,1") + "</strong><strong>-</strong><strong>" +
                link("1Cr", "9,44", "9,44") + "</strong>) <br /> -" + link("1Cr", "9,44", "9,44") + "&nbsp;Testo.")
        [n] = nc.parse_page(note(7, "1,1", body), 13)
        self.assertEqual(n.body, "(<b>1,1</b><b>-</b><b>9,44</b>)\n1,1-9,44 Testo.")
        self.assertEqual(spans(n)[-1], ("1Cr", "1,1-9,44", "1,1-9,44"))
        [m] = nc.parse_page(note(8, "1,4", "-" + link("Dt", "4,43", "4,43") + "&nbsp;Testo."), 5)
        self.assertEqual((m.body, spans(m)), ("1,4-4,43 Testo.", [("Dt", "1,4-4,43", "1,4-4,43")]))

    def test_theRangesStartKeepsTheLetterTheNotePrintsItWith(self):
        body = ("<b>TITOLO</b> (" + link("At", "8,1b", "8,1b") + "<strong>-</strong>" + link("At", "14,28", "14,28") +
                ") <br /> -" + link("At", "14,28", "14,28") + " Testo.")
        [n] = nc.parse_page(note(10, "8,1", body), 51)
        self.assertEqual(spans(n)[-1], ("At", "8,1b-14,28", "8,1b-14,28"))

    def test_aDashInsideALineIsLeftAlone(self):
        [n] = nc.parse_page(note(9, "1,1", "Testo -" + link("Gen", "2,3", "2,3") + "."), 1)
        self.assertEqual((n.body, spans(n)), ("Testo -2,3.", [("Gen", "2,3", "2,3")]))


class ResolveTest(unittest.TestCase):
    def test_aRangeAnchorsToItsFirstVerseWithItsLast(self):
        self.assertEqual(nc.anchor_for(1, "1,1-2,4a", INDEX), ((1, 1, 1, "", "", ""), (1, 2, 4)))
        self.assertEqual(nc.anchor_for(1, "1,1-31", INDEX), ((1, 1, 1, "", "", ""), (1, 1, 31)))
        self.assertEqual(nc.anchor_for(1, "1,2", INDEX), ((1, 1, 2, "", "", ""), None))

    def test_aLetterTheTableDoesNotStoreFallsBackToTheVerse(self):
        self.assertEqual(nc.anchor_for(1, "1,4b", INDEX), ((1, 1, 4, "", "", ""), None))

    def test_estherAnchorsToTheGreekText(self):
        self.assertEqual(nc.anchor_for(19, "1,1", INDEX)[0], (19, 1, 1, "", "GREEK", ""))
        self.assertEqual(nc.anchor_for(19, "1,1a", INDEX)[0], (19, 1, 1, "a", "GREEK", ""))
        # A verse only the Hebrew text has.
        self.assertEqual(nc.anchor_for(19, "1,2", INDEX)[0], (19, 1, 2, "", "HEBREW", ""))

    def test_aRangeEndTheTableLacksIsNotRecorded(self):
        self.assertEqual(nc.anchor_for(1, "1,1-50,1", INDEX), ((1, 1, 1, "", "", ""), None))
        self.assertEqual(nc.resolve_ref("Gen", "1,1-50,1", INDEX), ((1, 1, 1, "", ""), None))

    def test_unusualLabels(self):
        self.assertEqual(nc.anchor_for(1, "1,2.5", INDEX)[0], (1, 1, 2, "", "", ""))
        self.assertEqual(nc.anchor_for(23, "8,2 (8,1)", INDEX)[0], (23, 8, 2, "", "", ""))
        self.assertIsNone(nc.anchor_for(1, "9,9", INDEX))

    def test_aOneChapterBookIsCitedByVerse(self):
        # Obadiah, Philemon, 2 and 3 John, Jude: "Abd 8-9", "Fm 24" are verses of chapter 1.
        self.assertEqual(nc.resolve_ref("Abd", "8-9", INDEX), ((38, 1, 8, "", ""), (38, 1, 9)))
        self.assertEqual(nc.resolve_ref("Fm", "24", INDEX), ((64, 1, 24, "", ""), None))
        self.assertEqual(nc.resolve_ref("Fm", "1,24", INDEX), ((64, 1, 24, "", ""), None))

    def test_citations(self):
        self.assertEqual(nc.resolve_ref("Sal", "8", INDEX), ((23, 8, None, "", ""), None))
        self.assertEqual(nc.resolve_ref("Gen", "1,22-2,3", INDEX), ((1, 1, 22, "", ""), (1, 2, 3)))
        self.assertEqual(nc.resolve_ref("Gen", "1,3.5", INDEX), ((1, 1, 3, "", ""), None))
        self.assertEqual(nc.resolve_ref("Gb", "40,4b", INDEX), ((22, 40, 4, "", ""), None))
        self.assertIsNone(nc.resolve_ref("Gen", "50,1", INDEX))
        self.assertIsNone(nc.resolve_ref("Xyz", "1,1", INDEX))


class NovaVulgataTest(unittest.TestCase):
    def test_aCitationAfterNVgIsANovaVulgataVerse(self):
        body = "24,1a NVg (" + link("Sir", "24,1", "24,1b") + ") aggiunge: x. 24,18 NVg (" + link("Sir", "24,40", "24,40") + ")"
        [n] = nc.parse_page(note(52098, "24,1", body), 28)
        self.assertEqual([r[4] for r in n.refs], ["NVBSE", "NVBSE"])
        rows = nc.ref_rows(n, CEI_SIR, [], NV)
        self.assertEqual([(r[2], r[6]) for r in rows], [((28, 24, 1, "b", ""), "NVBSE"), ((28, 24, 40, "", ""), "NVBSE")])

    def test_theNovaVulgataVerseIsReadFromThePrintedNumber(self):
        # The site's link says sel=24,1 for "24,1b": the printed number is the Nova Vulgata's.
        [n] = nc.parse_page(note(1, "24,1", "NVg (" + link("Sir", "24,1", "24,1b") + ")"), 28)
        self.assertEqual(n.refs[0][:2], ("Sir", "24,1b"))

    def test_anOrdinaryCitationStaysInTheNotesEdition(self):
        [n] = nc.parse_page(note(2, "24,1", "Cfr. " + link("Sir", "24,3", "Sir 24,3")), 28)
        self.assertIsNone(n.refs[0][4])

    def test_aNovaVulgataVerseItLacksIsReported(self):
        [n] = nc.parse_page(note(3, "24,1", "NVg (" + link("Sir", "24,60", "24,60") + ")"), 28)
        problems = []
        self.assertEqual(nc.ref_rows(n, CEI_SIR, problems, NV), [])
        self.assertEqual(problems[0][2], "unresolved-citation")

    def test_theDataHalfNamesTheEdition(self):
        notes = nc.collect([(28, note(4, "24,1", "NVg (" + link("Sir", "24,40", "24,40") + ")"))])
        sql = nc.to_sql(notes, CEI_SIR, [], NV)
        self.assertIn("span_start, span_end, edition)", sql)
        self.assertIn("'NVBSE')", sql)


class OutputTest(unittest.TestCase):
    def test_dataHalfDeletesThenInsertsWithTitlesAndLastVerses(self):
        notes = nc.collect([(1, note(5, "1,1-2,4a", "<b>INNO</b> " + link("Sal", "8", "Sal 8") + "; " + link("Gen", "50,1", "Gen 50,1")))])
        problems = []
        sql = nc.to_sql(notes, INDEX, problems)
        self.assertTrue(sql.startswith("BEGIN;"))
        self.assertIn("DELETE FROM note WHERE edition = 'CEI2008';", sql)
        self.assertIn("('CEI2008', 'footnote', NULL::text, '1,1-2,4a', 'INNO', 'Sal 8; Gen 50,1', '5')", sql)
        self.assertIn("last_book, last_chapter, last_verse", sql)
        self.assertIn("('5', 1, 1, 1, NULL::text, NULL::text, NULL::int, 'text', NULL::int, 1, 2, 4)", sql)
        self.assertIn("('5', 1, 23, 8, NULL::int, NULL::text, NULL::int, NULL::int, NULL::int, NULL::int, 0, 5)", sql)
        self.assertEqual(problems, [("5", "Gen 50,1", "unresolved-citation", "CEI2008 Gen 50,1")])
        self.assertTrue(sql.endswith("COMMIT;\n"))

    def test_aTitleOnlyNoteHasAnEmptyBody(self):
        notes = nc.collect([(1, note(8, "1,1", "<b>Solo titolo</b>"))])
        self.assertIn("('CEI2008', 'footnote', NULL::text, '1,1', 'Solo titolo', '', '8')", nc.to_sql(notes, INDEX, []))

    def test_anUnanchoredNoteIsReportedNotStored(self):
        notes = nc.collect([(1, note(7, "9,9", "X."))])
        problems = []
        sql = nc.to_sql(notes, INDEX, problems)
        self.assertNotIn("'7')", sql)
        self.assertEqual(problems, [("7", "9,9", "no-verse", "")])


class CorrectionsTest(unittest.TestCase):
    def test_aCitationFileCorrectsDropsAndReportsWhatItDidNotUse(self):
        import tempfile
        notes = nc.collect([(1, note(5, "1,1", link("Pr", "1,2", "1,2") + " e " + link("Gen", "6,5", "6,5") + " kg"))])
        with tempfile.TemporaryDirectory() as d:
            p = Path(d) / "c.tsv"
            p.write_text("5\tPr 1,2\tGen 1,2\town book\n5\tGen 6,5\t-\tmeasure\n9\tGen 1,1\t-\tgone\n", encoding="utf-8")
            problems = nc.correct_citations(notes, p)
        self.assertEqual(notes["5"].refs, [("Gen", "1,2", 0, 3, None)])
        self.assertEqual(problems, [("9", "Gen 1,1", "unused-correction", "")])


class MainTest(unittest.TestCase):
    def test_anArchiveWithNoNotesWritesNothing(self):
        import tempfile
        with tempfile.TemporaryDirectory() as d:
            dump = Path(d) / "cei.copy"
            dump.write_text("1\t1\t1\t1\t\t\t\t\tT\t\t\t\n", encoding="utf-8")
            out = Path(d) / "out.sql"
            with self.assertRaises(SystemExit):
                nc.main(["--html", str(Path(d) / "missing"), "--dump", str(dump), "--out", str(out), "--report", str(Path(d) / "r.tsv")])
            self.assertFalse(out.exists())


if __name__ == "__main__":
    unittest.main()
