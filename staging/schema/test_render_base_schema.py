import unittest
import render_base_schema as builder


class RenderTests(unittest.TestCase):
    def test_reviewed_source(self):
        sql = builder.render(builder.SOURCE.read_bytes())
        self.assertIn("USE tphrstaging;", sql)
        self.assertNotIn("USE tp_crm", sql)
        self.assertEqual(sql.count("USE tphrstaging;"), 1)
        self.assertIn("!DISABLED", sql)
        self.assertIn("example.invalid", sql)
        self.assertIn("'notification_line_enabled','false'", sql)
        self.assertIn("'notification_email_enabled','false'", sql)

    def test_any_modified_source_rejected(self):
        for extra in (b"\n-- harmless change\n", b"\nUSE tp_crm;\n", b"\nDROP TABLE users;\n"):
            with self.subTest(extra=extra), self.assertRaises(ValueError):
                builder.render(builder.SOURCE.read_bytes() + extra)


if __name__ == "__main__":
    unittest.main()
