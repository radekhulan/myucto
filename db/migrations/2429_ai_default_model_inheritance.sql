ALTER TABLE supplier ALTER COLUMN anthropic_default_model DROP DEFAULT;

UPDATE supplier
   SET anthropic_default_model = NULL
 WHERE anthropic_api_key_enc IS NULL
   AND anthropic_default_model = 'claude-haiku-4-5';
