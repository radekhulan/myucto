INSERT INTO submission_recipients
  (supplier_id, code, name, business_id, address, kind, isds_box_id,
   source_url, source_note, is_active)
SELECT NULL, 'zp_vozp_hoz_201', 'Vojenská zdravotní pojišťovna České republiky (ústředí)',
       '47114975', 'Drahobejlova 1404/4, 190 00 Praha 9', 'health_insurer', 'p3aaext',
       'https://portal.gov.cz/sluzby-vs/oznameni-zamestnavatele-o-nastupu-zamestnance-do-zamestnani-S686',
       'Schránka ústředí VoZP pro oznámení zaměstnavatele', 1
WHERE NOT EXISTS (
  SELECT 1 FROM submission_recipients WHERE supplier_id IS NULL AND code = 'zp_vozp_hoz_201'
);
