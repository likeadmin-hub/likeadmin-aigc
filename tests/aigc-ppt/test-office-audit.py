from pathlib import Path
import runpy
import unittest

collisions = runpy.run_path(str(Path(__file__).with_name("office-audit.py")))['collisions']


def char(x, y, text='成'):
    return dict(x0=x, top=y, x1=x + 20, bottom=y + 22, height=22, width=20, text=text, upright=True)


class OfficeAudit(unittest.TestCase):
    def test_wrapped_figures_collide(self):
        self.assertEqual(collisions([char(2, 15), char(5, 21, '3')], 80, 90)['overlap'], 1)

    def test_kerning_and_whitespace(self):
        cs = [char(2, 13), char(2, 13, ' '), char(20, 13), char(2, 32)]
        self.assertEqual(collisions(cs, 80, 90), dict(text=3, overlap=0, outside=0))

    def test_off_canvas(self):
        self.assertEqual(collisions([char(-6, 2), char(31, 60)], 45, 100)['outside'], 2)


if __name__ == '__main__':
    unittest.main()
