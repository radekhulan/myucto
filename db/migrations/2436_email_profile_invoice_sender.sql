-- Výslovný souhlas správce s použitím profilu při ručním odeslání faktury
-- z účtu se stejnou adresou. Stávající profily způsob odesílání nemění.
ALTER TABLE email_profiles
  ADD COLUMN IF NOT EXISTS invoice_sender_by_login TINYINT(1) NOT NULL DEFAULT 0;
