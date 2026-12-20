-- Repo sazba ČNB k prvnímu dni pololetí pro úrok z prodlení (NV 351/2013 Sb., § 2):
-- seed z migrace 1048 končí 1. 7. 2025, výpočet pak tiše bral 3,50 % i pro rok 2027.
--   1. 1. 2026: 3,50 % (beze změny od května 2025),
--   1. 7. 2026: 3,75 % (zvýšení bankovní radou 18. 6. 2026),
--   1. 1. 2027: 4,00 % (zvýšení 5. 11. 2026, 17. 12. 2026 ponecháno).
-- Zdroj: rozhodnutí bankovní rady ČNB, https://www.cnb.cz/cs/menova-politika/br-zapisy-z-jednani/
-- INSERT IGNORE: řádek, který admin už zadal v UI (Účetnictví → Repo sazba ČNB), se nepřepíše.
SET NAMES utf8mb4;
INSERT IGNORE INTO cnb_repo_rates (valid_from, rate, note) VALUES
  ('2026-01-01', 3.500, 'zdroj: ČNB, seed 2026-12'),
  ('2026-07-01', 3.750, 'zdroj: ČNB, seed 2026-12'),
  ('2027-01-01', 4.000, 'zdroj: ČNB, seed 2026-12');
