-- Odkdy jsou API tokeny se zápisem kvůli překročení licence jen pro čtení.
--
-- PROČ: licence může započítávat ručně vytvořené tokeny se zápisem jako
-- uživatele. Při překročení počtu dostane zákazník lhůtu a potom tokeny
-- přejdou na čtení, dokud nedokoupí uživatele nebo neuvolní místo. Termín se
-- musí pamatovat, jinak by se lhůta počítala stále znovu. NULL = bez překročení.

SET NAMES utf8mb4;

ALTER TABLE license
  ADD COLUMN IF NOT EXISTS write_tokens_read_only_from DATETIME NULL
    COMMENT 'od kdy jsou započítávané API tokeny jen pro čtení; NULL = počet uživatelů není překročen'
    AFTER last_check_ok;
