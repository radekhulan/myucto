-- Fondy konceptů posouzení J6 uložené bez kotvy mezi členy: náhled je odmítal, dokud uživatel kotvu nepřidal ještě jednou.
-- Kotvu, která už je členem (i jiného fondu téhož druhu v konceptu), nechává být: o takovém střetu rozhoduje uživatel.
INSERT INTO nonprofit_tax_draft_funding_members(supplier_id, draft_id, pool_kind, anchor, member_id)
SELECT p.supplier_id, p.draft_id, p.pool_kind, p.anchor, p.anchor
FROM nonprofit_tax_draft_funding_pools p
WHERE NOT EXISTS (
    SELECT 1 FROM nonprofit_tax_draft_funding_members m
    WHERE m.supplier_id = p.supplier_id AND m.draft_id = p.draft_id AND m.member_id = p.anchor AND m.pool_kind = p.pool_kind
);
