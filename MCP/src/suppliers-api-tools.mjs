import { endpoint } from './endpoint-tool.mjs';

export const API_SUPPLIERS_TOOLS = [
  endpoint('get_supplier', 'Detail konkrétního dodavatele',
    'Vrátí detail jedné firmy, ke které má uživatel přístup.',
    '/suppliers/{id}', {
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
  }),
  endpoint('license_usage', 'Využití licence',
    'Přehled využití licence celé instalace (jen superadmin): aktivní uživatelé, kolik z nich '
    + 'zabírá licenční místo, kolik je jen pro čtení a počty mzdových uživatelů a zaměstnanců. '
    + 'U hostované účetní kanceláře rozdělí uživatele s místem na členy jedné firmy a ostatní, '
    + 'včetně seznamu. Nevyžaduje supplier_id.',
    '/license-usage'),
];
