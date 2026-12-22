import { endpoint, previewRecord } from './endpoint-tool.mjs';
import { ToolArgumentsError } from './tool-args.mjs';
import { pick } from './tool-schema.mjs';
import { seg } from './tool-shared.mjs';

const PROMO_PRICES = {
  type: 'array',
  description: 'Úplný seznam akčních cen. Vynechané akční ceny se odeberou.',
  minItems: 0,
  maxItems: 50,
  items: {
    type: 'object',
    description: 'Jedna akce s cenou, měnou, dobou platnosti a případným množstevním limitem.',
    properties: {
      id: { type: ['integer', 'null'], description: 'Existující akce k úpravě; prázdné = nová.', minimum: 1 },
      currency_code: { type: 'string', description: 'Třípísmenný kód měny ISO 4217, například CZK nebo EUR.', minLength: 3, maxLength: 3, default: 'CZK' },
      promo_price: { type: 'number', description: 'Akční cena bez DPH. Povinná u nové akce. U existující akce s ID ji vynecháním zachováte.', minimum: 0 },
      label: { type: ['string', 'null'], description: 'Krátký název akce.', maxLength: 60 },
      valid_from: { type: ['string', 'null'], description: 'Začátek platnosti včetně; null = bez omezení zdola.', format: 'date' },
      valid_to: { type: ['string', 'null'], description: 'Konec platnosti včetně; null = bez omezení shora.', format: 'date' },
      qty_mode: {
        type: 'string',
        description: '`stock` = do vyprodání zásob (strop = živý stav skladu, doskladnění akci obnoví); `limited` = pevný rozpočet `qty_limit` kusů odečítaný prodejem; `unlimited` = bez množstevního stropu.',
        enum: ['stock', 'limited', 'unlimited'],
        default: 'stock',
      },
      qty_limit: { type: ['number', 'null'], description: 'Povinné a kladné pro `qty_mode=limited`, jinak se ignoruje.' },
      is_active: { type: 'boolean', description: 'Zda je záznam aktivní a lze jej běžně používat.', default: true },
      note: { type: ['string', 'null'], description: 'Volitelná poznámka.', maxLength: 255 },
    },
    additionalProperties: false,
  },
};

function promoEndpoint(...definition) {
  const tool = endpoint(...definition);
  return {
    ...tool,
    async run(client, args, name) {
      const index = args.promo_prices?.findIndex((row) => row.id == null && row.promo_price === undefined);
      if (index >= 0) {
        throw new ToolArgumentsError(tool.name, [`promo_prices[${index}].promo_price je pro novou akci povinná.`]);
      }
      return tool.run(client, args, name);
    },
  };
}

export const API_STOCK_TOOLS = [
  endpoint('get_eshop_category_dimensions', 'Výchozí dimenze kategorie produktů',
    'Výchozí dimenze kategorie produktů. Platí pro produkty, jejichž primární kategorie (nebo nadřízená kategorie) je nese a produkt sám hodnotu typu nemá.',
    '/eshop/categories/{id}/dimensions', {
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
  }),
  endpoint('get_eshop_currency', 'Detail měny',
    'Detail měny.',
    '/eshop/currencies/{id}', {
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
  }),
  endpoint('get_eshop_locale', 'Detail jazyka',
    'Detail jazyka.',
    '/eshop/locales/{id}', {
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
  }),
  endpoint('create_eshop_packaging_unit', 'Vytvoří balení',
    'Vytvoří balení.',
    '/eshop/packaging-units', {
    method: 'POST',
    body: {
      code: { type: 'string', description: 'Kód v číselníku.', maxLength: 20 },
      name: { type: 'string', description: 'Název.', maxLength: 100 },
      is_active: { type: 'boolean', description: 'Zda je záznam aktivní a lze jej běžně používat.', default: true },
      display_order: { type: 'integer', description: 'Pořadí zobrazení. Menší čísla se zobrazí dříve.', default: 0 },
    },
    required: ['code', 'name'],
  }),
  endpoint('get_eshop_packaging_unit', 'Detail balení',
    'Detail balení.',
    '/eshop/packaging-units/{id}', {
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
  }),
  endpoint('update_eshop_packaging_unit', 'Upraví balení',
    'Upraví balení. Kód balení, které používá nějaká karta (`usage_count` > 0), nejde změnit (422 `packaging_unit_code_in_use`).',
    '/eshop/packaging-units/{id}', {
    method: 'PUT',
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
    body: {
      code: { type: 'string', description: 'Kód v číselníku.', maxLength: 20 },
      name: { type: 'string', description: 'Název.', maxLength: 100 },
      is_active: { type: 'boolean', description: 'Zda je záznam aktivní a lze jej běžně používat.', default: true },
      display_order: { type: 'integer', description: 'Pořadí zobrazení. Menší čísla se zobrazí dříve.', default: 0 },
    },
    required: ['code', 'name'],
  }),
  endpoint('delete_eshop_packaging_unit', 'Smaže balení',
    'Smaže balení. Pro provedení je potřeba confirm: true.',
    '/eshop/packaging-units/{id}', {
    method: 'DELETE',
    confirm: true,
    preview: '/eshop/packaging-units/{id}',
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
  }),
  endpoint('create_eshop_price_level', 'Vytvoří cenovou hladinu',
    'Vytvoří cenovou hladinu.',
    '/eshop/price-levels', {
    method: 'POST',
    body: {
      code: { type: 'string', description: 'Bez mezer.', maxLength: 50 },
      name: { type: 'string', description: 'Název.', maxLength: 100 },
      default_discount_pct: {
        type: ['string', 'number'],
        description: 'Sleva v %, záporná hodnota je přirážka; −999,999 až 100, nejvýš 3 desetinná místa.',
        default: 0,
      },
      is_active: { type: 'boolean', description: 'Zda je záznam aktivní a lze jej běžně používat.', default: true },
      display_order: { type: 'integer', description: 'Pořadí zobrazení. Menší čísla se zobrazí dříve.', default: 0 },
    },
    required: ['code', 'name'],
  }),
  endpoint('update_eshop_price_level', 'Upraví cenovou hladinu',
    'Upraví cenovou hladinu. Kód hladiny není cizí klíč, takže jde měnit i u používané hladiny.',
    '/eshop/price-levels/{id}', {
    method: 'PUT',
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
    body: {
      code: { type: 'string', description: 'Bez mezer.', maxLength: 50 },
      name: { type: 'string', description: 'Název.', maxLength: 100 },
      default_discount_pct: {
        type: ['string', 'number'],
        description: 'Sleva v %, záporná hodnota je přirážka; −999,999 až 100, nejvýš 3 desetinná místa.',
        default: 0,
      },
      is_active: { type: 'boolean', description: 'Zda je záznam aktivní a lze jej běžně používat.', default: true },
      display_order: { type: 'integer', description: 'Pořadí zobrazení. Menší čísla se zobrazí dříve.', default: 0 },
    },
    required: ['code', 'name'],
  }),
  endpoint('delete_eshop_price_level', 'Smaže cenovou hladinu i s jejími pravidly',
    'Smaže cenovou hladinu i s jejími pravidly. Pro provedení je potřeba confirm: true.',
    '/eshop/price-levels/{id}', {
    method: 'DELETE',
    confirm: true,
    preview: '/eshop/price-levels/{id}',
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
  }),
  endpoint('replace_eshop_price_level_rules', 'Nahradí celou sadu pravidel cenové hladiny',
    'Nahradí všechna dosavadní pravidla vybrané cenové hladiny zadaným seznamem. Pro provedení je potřeba confirm: true.',
    '/eshop/price-levels/{id}/rules', {
    method: 'PUT',
    arrayBody: 'rules',
    confirm: true,
    preview: '/eshop/price-levels/{id}/rules',
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
    body: {
      rules: {
        type: 'array',
        description: 'Úplný seznam pravidel této cenové hladiny.',
        maxItems: 2000,
        items: {
          type: 'object',
          description: 'Jedno pravidlo cenové hladiny pro zboží, kategorii nebo výrobce.',
          properties: {
            match_type: { type: 'string', description: '`product` pro zboží, `category` pro kategorii, `manufacturer` pro výrobce.', enum: ['product', 'category', 'manufacturer'] },
            match_id: { type: 'integer', description: 'ID zboží, kategorie nebo výrobce podle hodnoty `match_type`.', minimum: 1 },
            rule_type: { type: 'string', description: 'fixed jen pro product a vždy s měnou.', enum: ['discount_pct', 'fixed'] },
            discount_pct: {
              type: ['string', 'number', 'null'],
              description: 'Povinné pro discount_pct; sleva v %, záporná hodnota je přirážka; −999,999 až 100, nejvýš 3 desetinná místa.',
            },
            fixed_price: { type: ['string', 'number', 'null'], description: 'Povinné pro fixed; ≥ 0, nejvýš 6 desetinných míst.' },
            currency_code: { type: ['string', 'null'], description: 'Kód měny ISO 4217. U pevné ceny je povinný.', minLength: 3, maxLength: 3 },
            priority: { type: 'integer', description: 'Priorita pravidla při více shodách stejného typu. Vyšší číslo má přednost.', default: 0 },
          },
          additionalProperties: false,
          required: ['match_type', 'match_id', 'rule_type'],
        },
      },
    },
    required: ['rules'],
  }),
  endpoint('list_eshop_pricing_exchange_rates', 'Seznam obchodních kurzů',
    'Seznam obchodních kurzů.',
    '/eshop/pricing/exchange-rates', {
    query: { limit: { type: 'integer', description: 'Nejvyšší počet záznamů.', minimum: 1, maximum: 1000, default: 500 } },
  }),
  endpoint('preview_eshop_price_matrix', 'Náhled hromadné změny cenové matice',
    'Založí úlohu, která vypočítá návrh změny cen. Ceny změní až potvrzené použití hotového návrhu.',
    '/eshop/pricing/matrix/preview', {
    method: 'POST',
    body: {
      selection: {
        type: 'object',
        description: 'Výběr skladových karet podle seznamu ID.',
        properties: {
          all_matching: { type: 'boolean', enum: [false], description: 'Pro výběr konkrétních skladových karet podle `ids` zadejte `false`.' },
          ids: {
            type: 'array',
            description: 'Seznam ID skladových karet zahrnutých do náhledu.',
            minItems: 1,
            maxItems: 30000,
            items: { type: 'integer', description: 'ID záznamu.', minimum: 1 },
          },
        },
        additionalProperties: false,
        required: ['ids'],
      },
      options: {
        type: 'object',
        description: 'Nastavení výpočtu, včetně měn, data a případných ručních změn.',
        properties: {
          currencies: {
            type: 'array',
            minItems: 1,
            description: 'Seznam kódů měn, pro které se má cenová matice vypočítat.',
            items: { type: 'string', description: 'Třípísmenný kód měny, například CZK nebo EUR.' },
          },
          on_date: { type: 'string', description: 'Datum, ke kterému se použijí platné kurzy a pravidla cenotvorby.', format: 'date' },
          ensure_missing: { type: 'boolean', description: 'Při `true` navrhne také vytvoření chybějících cen.' },
          reprice: { type: 'boolean', description: 'Při `true` navrhne přepočet existujících cen podle platných pravidel.' },
          deviation_threshold_pct: { type: 'string', description: 'Procentní hranice pro označení cenové odchylky. Výchozí hodnota je 10 %.', pattern: '^-?\\d+(\\.\\d+)?$' },
          overrides: {
            type: 'array',
            description: 'Seznam výslovných změn ceny pro jednotlivé dvojice zboží a měna.',
            items: {
              type: 'object',
              description: 'Změna pro jednu skladovou kartu a měnu.',
              properties: {
                item_id: { type: 'integer', description: 'ID skladové karty.', minimum: 1 },
                currency_code: { type: 'string', description: 'Třípísmenný kód měny ISO 4217, například CZK nebo EUR.' },
                operation: {
                  type: 'string',
                  description: '`lock_current` uzamkne současnou cenu, `set_fixed` zadá pevnou cenu, `unlock_to_rules` vrátí výpočet podle pravidel, `delete` cenu odstraní a `upsert` ji doplní nebo upraví.',
                  enum: ['lock_current', 'set_fixed', 'unlock_to_rules', 'delete', 'upsert'],
                },
                fixed_price: { type: 'string', description: 'Pevná jednotková cena bez DPH ve zvolené měně.' },
                rounding: { type: 'string', description: 'Zaokrouhlení ceny. `none` ponechá hodnotu, číselná volba určuje krok, `9_ending` cenu zakončenou devítkou.', enum: ['none', '0.01', '0.10', '0.50', '1', '9_ending'] },
              },
              additionalProperties: false,
              required: ['item_id', 'currency_code', 'operation'],
            },
          },
        },
        additionalProperties: false,
        required: ['currencies'],
      },
    },
    required: ['selection', 'options'],
  }),
  endpoint('apply_eshop_price_matrix', 'Použití náhledu cenové matice',
    'Použití náhledu cenové matice. Pro provedení je potřeba confirm: true.',
    '/eshop/pricing/matrix/{id}/apply', {
    method: 'POST',
    confirm: true,
    preview: async (c, a, tool) => {
      const { job, items, pagination } = await c.get(`/eshop/pricing/matrix/${seg(a.id)}/items`, { status: 'ready' }, tool);
      return { job, count: pagination.total, items, shown: items.length };
    },
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
  }),
  endpoint('preview_stock_receipt_import', 'Náhled příjmu dodávky z řádků',
    'Náhled příjmu dodávky (např. z dodacího listu v CSV nebo XLSX přepsaného do řádků). Každý řádek je jedna varianta s EAN, množstvím a nákupní cenou v Kč bez DPH. '
      + 'Řádky se párují s kartami podle kódu dodavatele a EAN, opakované EAN se sečtou (cena je vážený průměr). Vrátí spárované řádky, nové karty, chyby a `token`. '
      + 'Nic se nezakládá; ukažte náhled uživateli a po souhlasu zavolejte `confirm_stock_receipt_import` s tokenem (platí 24 hodin). '
      + 'Řádek s chybou (`errors`) potvrzení blokuje, upozornění (`warnings`) ne.',
    '/stock/receipt-import/preview', {
    method: 'POST',
    body: {
      rows: {
        type: 'array',
        description: 'Řádky dodávky, nejvýš 5000.',
        maxItems: 5000,
        items: {
          type: 'object',
          properties: {
            ean: { type: 'string', description: 'EAN varianty (8, 12, 13 nebo 14 číslic).' },
            quantity: { type: ['number', 'string'], description: 'Množství větší než nula, nejvýš 3 desetinná místa.' },
            unit: { type: 'string', description: 'Měrná jednotka; u nové karty výchozí `ks`.' },
            purchase_price: { type: ['number', 'string'], description: 'Nákupní cena za MJ v Kč bez DPH (ocenění příjemky).' },
            sale_price: { type: ['number', 'string'], description: 'Prodejní cena za MJ v Kč bez DPH pro novou kartu.' },
            vat_rate: { type: ['number', 'string'], description: 'Sazba DPH v procentech, například 21.' },
            model_code: { type: 'string', description: 'Kód modelu výrobce. Nové karty se stejným kódem se seskupí jako varianty jednoho hlavního produktu (chybějící se založí); varianty rozliší výběrové parametry z `attribute_values`.' },
            manufacturer_name: { type: 'string', description: 'Název výrobce.' },
            name: { type: 'string', description: 'Název nové karty; u nového EAN povinný.' },
            sku: { type: 'string', description: 'Kód nové karty; bez zadání se použije EAN.' },
            vendor_sku: { type: 'string', description: 'Kód zboží u dodavatele.' },
            note: { type: 'string', description: 'Poznámka nové karty.' },
            attribute_values: {
              type: 'object',
              description: 'Hodnoty parametrů nové karty: ID parametru => hodnota (např. velikost, barva).',
              additionalProperties: { type: 'string' },
            },
          },
          required: ['ean', 'quantity', 'purchase_price'],
        },
      },
      warehouse_id: { type: 'integer', description: 'ID skladu. Povinné, pokud se nedoplňuje existující koncept.', minimum: 1 },
      doc_date: { type: 'string', description: 'Datum příjemky (RRRR-MM-DD); výchozí dnes.', format: 'date' },
      vendor_id: { type: 'integer', description: 'ID dodavatele z adresáře.', minimum: 1 },
      document_id: { type: 'integer', description: 'ID konceptu příjemky, do kterého se řádky přidají.', minimum: 1 },
      description: { type: 'string', description: 'Popis příjemky.', maxLength: 255 },
      options: {
        type: 'object',
        description: 'Volby zápisu; všechny jsou výchozí vypnuté.',
        properties: {
          create_missing_manufacturers: { type: 'boolean', description: 'Založí chybějící výrobce.' },
          create_missing_attribute_options: { type: 'boolean', description: 'Založí chybějící hodnoty výběrových parametrů.' },
          fill_empty_card_fields: { type: 'boolean', description: 'Doplní u spárovaných karet jen prázdné údaje (EAN, DPH, výrobce, prodejní cena).' },
          remember_vendor_sku: { type: 'boolean', description: 'Zapamatuje kód dodavatele u karty (vyžaduje vendor_id).' },
          update_vendor_offers: { type: 'boolean', description: 'Uloží nákupní cenu jako nabídku dodavatele (vyžaduje vendor_id).' },
        },
        additionalProperties: false,
      },
    },
    required: ['rows'],
  }),
  endpoint('confirm_stock_receipt_import', 'Vytvoří koncept příjemky z náhledu',
    'Potvrdí náhled z `preview_stock_receipt_import`: založí nové karty (případně výrobce, hodnoty parametrů a hlavní produkty modelů) a vytvoří koncept příjemky, nebo řádky přidá do zadaného konceptu. '
      + 'Příjemka zůstane rozpracovaná a stav zásob se nemění; naskladní až `post_stock_document`. '
      + 'Opakované volání se stejným tokenem vrátí původní výsledek (`already_applied: true`). Když se data mezitím změnila (409 `preview_stale`), vytvořte nový náhled.',
    '/stock/receipt-import/confirm', {
    method: 'POST',
    body: {
      token: { type: 'string', description: 'Token z náhledu.', pattern: '^[0-9a-f]{64}$' },
    },
    required: ['token'],
  }),
  endpoint('list_eshop_price_matrix_items', 'Položky cenové matice',
    'Položky cenové matice.',
    '/eshop/pricing/matrix/{id}/items', {
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
    query: {
      page: { type: 'integer', description: 'Číslo stránky od 1.', default: 1, minimum: 1 },
      limit: { type: 'integer', description: 'Nejvyšší počet záznamů.', default: 50, minimum: 1 },
      status: {
        type: 'string',
        description: 'Stav záznamu.',
        enum: ['pending', 'ready', 'applied', 'unchanged', 'failed', 'conflict', 'skipped'],
      },
      currency: { type: 'string', description: 'Třípísmenný kód měny, například CZK nebo EUR.' },
      issue: { type: 'string', description: 'Typ zjištěného problému: chybějící cena (`missing_price`), ručně nastavená cena (`manual_override`) nebo odchylka (`deviation`).', enum: ['missing_price', 'manual_override', 'deviation'] },
    },
  }),
  endpoint('list_eshop_pricing_profiles', 'Seznam cenových profilů',
    'Seznam cenových profilů.',
    '/eshop/pricing/profiles'),
  endpoint('list_eshop_pricing_rules', 'Seznam cenových pravidel',
    'Seznam cenových pravidel.',
    '/eshop/pricing/rules'),
  endpoint('list_eshop_product_masters', 'Seznam neprodejných masterů produktů',
    'Seznam neprodejných masterů produktů.',
    '/eshop/product-masters', {
    query: {
      status: { type: 'string', description: 'Stav záznamu.', enum: ['active', 'archived', 'all'], default: 'active' },
      query: { type: 'string', description: 'Hledaný text.' },
      page: { type: 'integer', description: 'Číslo stránky od 1.', minimum: 1, default: 1 },
      limit: { type: 'integer', description: 'Nejvyšší počet záznamů.', minimum: 1, maximum: 200, default: 50 },
    },
  }),
  endpoint('create_eshop_product_master', 'Vytvoření masteru produktu',
    'Vytvoření masteru produktu.',
    '/eshop/product-masters', {
    method: 'POST',
    body: {
      name: { type: 'string', description: 'Název.', maxLength: 255 },
      manufacturer_id: { type: ['integer', 'null'], description: 'ID výrobce.', minimum: 1 },
      axis_attribute_ids: {
        type: 'array',
        description: 'ID parametrů, jejichž hodnoty tvoří osy variant, například barva nebo velikost.',
        maxItems: 8,
        items: { type: 'integer', description: 'ID parametru, který určuje osu variant.', minimum: 1 },
      },
      i18n: {
        type: 'array',
        description: 'Jazykové verze obsahu produktu.',
        items: {
          type: 'object',
          description: 'Jedna jazyková verze obsahu produktu.',
          properties: {
            locale: { type: 'string', description: 'Kód jazyka, například `cs` nebo `en`.', maxLength: 5 },
            name: { type: 'string', description: 'Název.', maxLength: 255 },
            short_desc: { type: ['string', 'null'], description: 'Krátký popis produktu v daném jazyce.', maxLength: 500 },
            description: { type: ['string', 'null'], description: 'Podrobný popis produktu v daném jazyce.' },
            seo_title: { type: ['string', 'null'], description: 'Titulek produktu pro vyhledávače v daném jazyce.', maxLength: 255 },
            seo_description: { type: ['string', 'null'], description: 'Popis produktu pro vyhledávače v daném jazyce.', maxLength: 320 },
          },
          additionalProperties: false,
          required: ['locale', 'name'],
        },
      },
    },
    required: ['name'],
  }),
  endpoint('get_eshop_product_master', 'Detail masteru, os a variant s efektivním obsahem',
    'Detail masteru, os a variant s efektivním obsahem.',
    '/eshop/product-masters/{id}', {
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
  }),
  endpoint('update_eshop_product_master', 'Úprava masteru produktu',
    'Úprava masteru produktu.',
    '/eshop/product-masters/{id}', {
    method: 'PUT',
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
    body: {
      name: { type: 'string', description: 'Název.', maxLength: 255 },
      manufacturer_id: { type: ['integer', 'null'], description: 'ID výrobce.', minimum: 1 },
      axis_attribute_ids: {
        type: 'array',
        description: 'ID parametrů, jejichž hodnoty tvoří osy variant, například barva nebo velikost.',
        maxItems: 8,
        items: { type: 'integer', description: 'ID parametru, který určuje osu variant.', minimum: 1 },
      },
      i18n: {
        type: 'array',
        description: 'Jazykové verze obsahu produktu.',
        items: {
          type: 'object',
          description: 'Jedna jazyková verze obsahu produktu.',
          properties: {
            locale: { type: 'string', description: 'Kód jazyka, například `cs` nebo `en`.', maxLength: 5 },
            name: { type: 'string', description: 'Název.', maxLength: 255 },
            short_desc: { type: ['string', 'null'], description: 'Krátký popis produktu v daném jazyce.', maxLength: 500 },
            description: { type: ['string', 'null'], description: 'Podrobný popis produktu v daném jazyce.' },
            seo_title: { type: ['string', 'null'], description: 'Titulek produktu pro vyhledávače v daném jazyce.', maxLength: 255 },
            seo_description: { type: ['string', 'null'], description: 'Popis produktu pro vyhledávače v daném jazyce.', maxLength: 320 },
          },
          additionalProperties: false,
          required: ['locale', 'name'],
        },
      },
      row_version: { type: 'integer', description: 'Aktuální verze záznamu z jeho detailu. U změny musí odpovídat uložené verzi.', minimum: 1 },
    },
    required: ['name', 'row_version'],
  }),
  endpoint('apply_eshop_product_content_transfer', 'Použití přenosu obsahu masteru',
    'Použití přenosu obsahu masteru. Pro provedení je potřeba confirm: true.',
    '/eshop/product-masters/{id}/content-transfer/apply', {
    method: 'POST',
    confirm: true,
    preview: async (c, a, tool) => {
      const master = await c.get(`/eshop/product-masters/${seg(a.id)}`, null, tool);
      const { items, pagination } = await c.get(`/eshop/jobs/${seg(a.preview_job_id)}/items`, { status: 'ready' }, tool);
      return { master, count: pagination.total, items, shown: items.length };
    },
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
    body: { preview_job_id: { type: 'integer', description: 'ID dokončeného náhledu přenosu obsahu.', minimum: 1 } },
    required: ['preview_job_id'],
  }),
  endpoint('preview_eshop_product_content_transfer', 'Náhled přenosu obsahu masteru',
    'Náhled přenosu obsahu masteru.',
    '/eshop/product-masters/{id}/content-transfer/preview', {
    method: 'POST',
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
    body: {
      master_row_version: { type: 'integer', description: 'Aktuální verze hlavního produktu z jeho detailu.', minimum: 1 },
      stock_item_ids: {
        type: 'array',
        description: 'ID skladových karet variant, do kterých se má obsah přenést.',
        minItems: 1,
        maxItems: 30000,
        items: { type: 'integer', description: 'ID skladové karty.', minimum: 1 },
      },
      fields: {
        type: 'array',
        description: 'Seznam polí hlavního produktu, která se mají přenést do variant.',
        minItems: 1,
        items: {
          type: 'string',
          description: '`manufacturer` pro výrobce nebo `i18n.<jazyk>.<pole>` pro konkrétní jazykový údaj, například `i18n.cs.name`.',
          pattern: '^(manufacturer|i18n\\.[a-z]{2}(-[A-Z]{2})?\\.(name|short_desc|description|seo_title|seo_description))$',
        },
      },
      overwrite: { type: 'boolean', description: 'Při `true` přepíše i vyplněné hodnoty variant. Při `false` vyplní pouze prázdné hodnoty.' },
    },
    required: ['master_row_version', 'stock_item_ids', 'fields', 'overwrite'],
  }),
  endpoint('attach_eshop_product_variants', 'Připojení variant k masteru produktu',
    'Připojení variant k masteru produktu. Pro provedení je potřeba confirm: true.',
    '/eshop/product-masters/{id}/variants', {
    method: 'POST',
    confirm: true,
    preview: async (c, a, tool) => {
      const master = await c.get(`/eshop/product-masters/${seg(a.id)}`, null, tool);
      const items = await Promise.all(a.variants.map(async ({ stock_item_id }) => {
        const product = await c.get(`/stock/items/${seg(stock_item_id)}`, null, tool);
        return pick(product, ['id', 'sku', 'name', 'status']);
      }));
      return { master, count: items.length, items };
    },
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
    body: {
      master_row_version: { type: 'integer', description: 'Aktuální verze hlavního produktu z jeho detailu.', minimum: 1 },
      variants: {
        type: 'array',
        description: 'Seznam skladových karet k připojení včetně hodnot parametrů variant.',
        minItems: 1,
        maxItems: 500,
        items: {
          type: 'object',
          description: 'Skladová karta, která se má připojit jako varianta.',
          properties: {
            stock_item_id: { type: 'integer', description: 'ID skladové karty.', minimum: 1 },
            row_version: { type: 'integer', description: 'Aktuální verze záznamu z jeho detailu. U změny musí odpovídat uložené verzi.', minimum: 1 },
            link_row_version: { type: 'integer', description: 'Aktuální verze vazby varianty na hlavní produkt z jeho detailu.', minimum: 1 },
            options: {
              type: 'array',
              description: 'Seznam hodnot parametrů, které určují variantu.',
              items: {
                type: 'object',
                description: 'Jeden parametr varianty a jeho vybraná hodnota.',
                properties: {
                  attribute_id: { type: 'integer', description: 'ID parametru produktu.', minimum: 1 },
                  option_id: { type: 'integer', description: 'ID hodnoty parametru.', minimum: 1 },
                },
                additionalProperties: false,
                required: ['attribute_id', 'option_id'],
              },
            },
            inheritance: {
              type: 'object',
              description: 'Nastavení, které údaje má varianta přebírat z hlavního produktu.',
              properties: {
                manufacturer: { type: 'boolean', description: 'Při `true` varianta přebírá výrobce z hlavního produktu.', default: true },
                i18n: {
                  type: 'object',
                  description: 'Přebírání přeložených údajů z hlavního produktu podle kódu jazyka.',
                  additionalProperties: {
                    type: 'object',
                    description: 'Volba přebírání jednotlivých textů v tomto jazyce.',
                    properties: {
                      name: { type: 'boolean', description: 'Název.', default: true },
                      short_desc: { type: 'boolean', description: 'Přebírat krátký popis v daném jazyce.', default: true },
                      description: { type: 'boolean', description: 'Přebírat podrobný popis v daném jazyce.', default: true },
                      seo_title: { type: 'boolean', description: 'Přebírat titulek pro vyhledávače v daném jazyce.', default: true },
                      seo_description: { type: 'boolean', description: 'Přebírat popis pro vyhledávače v daném jazyce.', default: true },
                    },
                    additionalProperties: false,
                  },
                },
              },
              additionalProperties: false,
            },
          },
          additionalProperties: false,
          required: ['row_version', 'stock_item_id'],
        },
      },
    },
    required: ['master_row_version', 'variants'],
  }),
  endpoint('update_eshop_product_variant', 'Úprava varianty masteru produktu',
    'Úprava varianty masteru produktu.',
    '/eshop/product-masters/{id}/variants/{item_id}', {
    method: 'PUT',
    params: {
      id: { type: 'integer', description: 'ID záznamu.', minimum: 1 },
      item_id: { type: 'integer', description: 'ID skladové karty.', minimum: 1 },
    },
    body: {
      stock_item_id: { type: 'integer', description: 'ID skladové karty.', minimum: 1 },
      row_version: { type: 'integer', description: 'Aktuální verze záznamu z jeho detailu. U změny musí odpovídat uložené verzi.', minimum: 1 },
      link_row_version: { type: 'integer', description: 'Aktuální verze vazby varianty na hlavní produkt z jeho detailu.', minimum: 1 },
      options: {
        type: 'array',
        description: 'Seznam hodnot parametrů, které určují variantu.',
        items: {
          type: 'object',
          description: 'Jeden parametr varianty a jeho vybraná hodnota.',
          properties: {
            attribute_id: { type: 'integer', description: 'ID parametru produktu.', minimum: 1 },
            option_id: { type: 'integer', description: 'ID hodnoty parametru.', minimum: 1 },
          },
          additionalProperties: false,
          required: ['attribute_id', 'option_id'],
        },
      },
      inheritance: {
        type: 'object',
        description: 'Nastavení, které údaje má varianta přebírat z hlavního produktu.',
        properties: {
          manufacturer: { type: 'boolean', description: 'Při `true` varianta přebírá výrobce z hlavního produktu.', default: true },
          i18n: {
            type: 'object',
            description: 'Přebírání přeložených údajů z hlavního produktu podle kódu jazyka.',
            additionalProperties: {
              type: 'object',
              description: 'Volba přebírání jednotlivých textů v tomto jazyce.',
              properties: {
                name: { type: 'boolean', description: 'Název.', default: true },
                short_desc: { type: 'boolean', description: 'Přebírat krátký popis v daném jazyce.', default: true },
                description: { type: 'boolean', description: 'Přebírat podrobný popis v daném jazyce.', default: true },
                seo_title: { type: 'boolean', description: 'Přebírat titulek pro vyhledávače v daném jazyce.', default: true },
                seo_description: { type: 'boolean', description: 'Přebírat popis pro vyhledávače v daném jazyce.', default: true },
              },
              additionalProperties: false,
            },
          },
        },
        additionalProperties: false,
      },
    },
    required: ['row_version', 'link_row_version'],
  }),
  endpoint('detach_eshop_product_variant', 'Osamostatnění varianty produktu',
    'Osamostatnění varianty produktu.',
    '/eshop/product-masters/{id}/variants/{item_id}/detach', {
    method: 'POST',
    params: {
      id: { type: 'integer', description: 'ID záznamu.', minimum: 1 },
      item_id: { type: 'integer', description: 'ID skladové karty.', minimum: 1 },
    },
    body: {
      row_version: { type: 'integer', description: 'Aktuální verze záznamu z jeho detailu. U změny musí odpovídat uložené verzi.', minimum: 1 },
      link_row_version: { type: 'integer', description: 'Aktuální verze vazby varianty na hlavní produkt z jeho detailu.', minimum: 1 },
    },
    required: ['row_version', 'link_row_version'],
  }),
  endpoint('set_eshop_product_master_lifecycle', 'Archivace nebo obnovení masteru produktu',
    'Archivace nebo obnovení masteru produktu. Pro provedení je potřeba confirm: true.',
    '/eshop/product-masters/{id}/{operation}', {
    method: 'POST',
    confirm: true,
    preview: '/eshop/product-masters/{id}',
    params: {
      id: { type: 'integer', description: 'ID záznamu.', minimum: 1 },
      operation: { type: 'string', description: 'Požadovaná změna stavu hlavního produktu: archivace nebo obnovení.', enum: ['archive', 'restore'] },
    },
    body: { row_version: { type: 'integer', description: 'Aktuální verze záznamu z jeho detailu. U změny musí odpovídat uložené verzi.', minimum: 1 } },
    required: ['row_version'],
  }),
  promoEndpoint('update_eshop_product_card', 'Upravit údaje skladové karty pro e-shop',
    'Uloží předaná nastavení karty v jednom kroku. Pro provedení je potřeba confirm: true.',
    '/eshop/products/{id}/editor', {
    method: 'PUT',
    confirm: true,
    preview: '/eshop/products/{id}',
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
    body: {
      row_version: { type: 'integer', description: 'Aktuální verze záznamu z jeho detailu. U změny musí odpovídat uložené verzi.', minimum: 1 },
      item: { type: 'object', description: 'Změny základních údajů skladové karty, například SKU, názvu nebo měrné jednotky.' },
      product: { type: 'object', description: 'Změny e-shopové části karty, například výrobce, kategorie nebo překlady.' },
      prices: {
        type: 'array',
        description: 'Seznam nastavení prodejních cen podle měny.',
        items: {
          type: 'object',
          description: 'Nastavení prodejní ceny v jedné měně.',
          properties: {
            currency_code: { type: 'string', description: 'Třípísmenný kód měny ISO 4217, například CZK nebo EUR.', pattern: '^[A-Za-z]{3}$' },
            price_mode: {
              type: 'string',
              description: '`markup` počítá přirážku, `target_margin` používá cílovou marži, `fixed` nastaví pevnou cenu.',
              enum: ['markup', 'target_margin', 'fixed'],
              default: 'markup',
            },
            markup_pct: {
              type: ['number', 'string', 'null'],
              description: 'Přirážka od -100 do 9999.999; v režimu target_margin marže od 0 včetně do 100 bez 100',
            },
            fixed_price: { type: ['number', 'string', 'null'], description: 'Nezáporná cena do 9999999999.999999' },
            rounding: {
              type: 'string',
              description: 'Zaokrouhlení ceny. `none` ponechá hodnotu, číselná volba určuje krok, `9_ending` cenu zakončenou devítkou.',
              enum: ['none', '0.01', '0.10', '0.50', '1', '9_ending'],
              default: 'none',
            },
            is_manual_override: { type: 'boolean', description: 'Při `true` je cena nastavena ručně a automatický přepočet ji nepřepíše.', default: false },
            use_pricing_rules: {
              type: 'boolean',
              description: 'Použít odpovídající cenový profil a pravidlo firmy místo lokálního výpočtu.',
              default: false,
            },
          },
          additionalProperties: false,
          required: ['currency_code'],
        },
      },
      promo_prices: PROMO_PRICES,
      vendors: { type: 'array', description: 'Seznam dodavatelů skladové karty a jejich nákupních údajů.', items: { type: 'object', description: 'Jeden dodavatel s nákupními údaji pro tuto kartu.' } },
    },
    required: ['row_version'],
  }),
  endpoint('get_eshop_product_effective_price', 'Platná (efektivní) cena karty zboží',
    'Platná (efektivní) cena karty zboží. Vrátí standardní cenu bez DPH nebo platnou akční cenu, pokud akce pokrývá celé požadované množství.',
    '/eshop/products/{id}/effective-price', {
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
    query: {
      currency: { type: 'string', description: 'Měna, ve které se má zjistit prodejní cena, například CZK.', minLength: 3, maxLength: 3, default: 'CZK' },
      qty: {
        type: 'number',
        description: 'Množství, pro které se cena posuzuje (rozhoduje o množstevním stropu akce).',
        default: 1,
      },
      on_date: { type: 'string', description: 'Datum, ke kterému se posuzuje platnost akce (default dnes).', format: 'date' },
    },
  }),
  endpoint('update_eshop_product_currency_prices', 'Doplní nebo upraví pouze uvedené měny',
    'Doplní nebo upraví pouze uvedené měny. Ostatní měny zůstávají zachovány.',
    '/eshop/products/{id}/prices', {
    method: 'PATCH',
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
    body: {
      prices: {
        type: 'array',
        description: 'Seznam nastavení prodejních cen podle měny.',
        items: {
          type: 'object',
          description: 'Nastavení prodejní ceny v jedné měně.',
          properties: {
            currency_code: { type: 'string', description: 'Třípísmenný kód měny ISO 4217, například CZK nebo EUR.', pattern: '^[A-Za-z]{3}$' },
            price_mode: {
              type: 'string',
              description: '`markup` počítá přirážku, `target_margin` používá cílovou marži, `fixed` nastaví pevnou cenu.',
              enum: ['markup', 'target_margin', 'fixed'],
              default: 'markup',
            },
            markup_pct: {
              type: ['number', 'string', 'null'],
              description: 'Přirážka od -100 do 9999.999; v režimu target_margin marže od 0 včetně do 100 bez 100',
            },
            fixed_price: { type: ['number', 'string', 'null'], description: 'Nezáporná cena do 9999999999.999999' },
            rounding: {
              type: 'string',
              description: 'Zaokrouhlení ceny. `none` ponechá hodnotu, číselná volba určuje krok, `9_ending` cenu zakončenou devítkou.',
              enum: ['none', '0.01', '0.10', '0.50', '1', '9_ending'],
              default: 'none',
            },
            is_manual_override: { type: 'boolean', description: 'Při `true` je cena nastavena ručně a automatický přepočet ji nepřepíše.', default: false },
            use_pricing_rules: {
              type: 'boolean',
              description: 'Použít odpovídající cenový profil a pravidlo firmy místo lokálního výpočtu.',
              default: false,
            },
          },
          additionalProperties: false,
          required: ['currency_code'],
        },
      },
      row_version: { type: 'integer', description: 'Volitelná očekávaná verze karty; při zadání vyžaduje shodu pod zámkem.', minimum: 1 },
    },
    required: ['prices'],
  }),
  endpoint('delete_eshop_product_currency_price', 'Odstraní cenu jedné měny',
    'Odstraní cenu jedné měny. Pro provedení je potřeba confirm: true.',
    '/eshop/products/{id}/prices/{currency}', {
    method: 'DELETE',
    confirm: true,
    preview: '/eshop/products/{id}/prices',
    params: {
      id: { type: 'integer', description: 'ID záznamu.', minimum: 1 },
      currency: { type: 'string', description: 'Kód měny, jejíž cenu chcete odebrat, například EUR.', pattern: '^(?:[A-Za-z]{3})$' },
    },
  }),
  endpoint('list_eshop_product_promo_prices', 'Akční (promoční) ceny karty zboží',
    'Akční (promoční) ceny karty zboží. Vrátí všechny akční ceny karty (i naplánované, vypnuté a prošlé), doplněné o dopočtený `qty_remaining` a `state`.',
    '/eshop/products/{id}/promo-prices', {
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
  }),
  promoEndpoint('replace_eshop_product_promo_prices', 'Nahradit akční ceny zboží',
    'Nahradí seznam akčních cen. Akci s ID aktualizuje, bez ID založí novou. Vynechanou akční cenu odebere. Pro provedení je potřeba confirm: true.',
    '/eshop/products/{id}/promo-prices', {
    method: 'PUT',
    confirm: true,
    preview: '/eshop/products/{id}/promo-prices',
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
    body: {
      promo_prices: PROMO_PRICES,
    },
    required: ['promo_prices'],
  }),
  endpoint('list_eshop_product_relations', 'Typované produktové vazby',
    'Typované produktové vazby.',
    '/eshop/products/{id}/relations', {
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
  }),
  endpoint('replace_eshop_product_relations', 'Nahrazení souvisejících produktů a příslušenství',
    'Nahrazení souvisejících produktů a příslušenství. Pro provedení je potřeba confirm: true.',
    '/eshop/products/{id}/relations', {
    method: 'PUT',
    confirm: true,
    preview: '/eshop/products/{id}/relations',
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
    body: {
      row_version: { type: 'integer', description: 'Aktuální verze záznamu z jeho detailu. U změny musí odpovídat uložené verzi.', minimum: 1 },
      items: {
        type: 'array',
        description: 'Úplný seznam příslušenství, náhrad a souvisejícího zboží.',
        maxItems: 500,
        items: {
          type: 'object',
          description: 'Vazba na jednu související skladovou kartu.',
          properties: {
            type: { type: 'string', description: 'Typ vztahu k produktu: příslušenství (`accessory`), náhrada (`replacement`) nebo související zboží (`related`).', enum: ['accessory', 'replacement', 'related'] },
            target_stock_item_id: { type: 'integer', description: 'ID související skladové karty.', minimum: 1 },
            display_order: { type: 'integer', description: 'Pořadí zobrazení. Menší čísla se zobrazí dříve.' },
          },
          additionalProperties: false,
          required: ['type', 'target_stock_item_id'],
        },
      },
    },
    required: ['row_version', 'items'],
  }),
  endpoint('list_service_customer_prices', 'Individuální ceny zákazníků u položky ceníku',
    'Individuální ceny zákazníků u položky ceníku. Vyžaduje oprávnění `price_list` alespoň ke čtení; samotná oprávnění k fakturám nebo pravidelné fakturaci nestačí.',
    '/price-list-items/{id}/customer-overrides', {
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
  }),
  endpoint('list_service_currency_prices', 'Ceny položky ceníku po měnách',
    'Ceny položky ceníku po měnách. Poslední cena v každé měně včetně archivovaných.',
    '/price-list-items/{id}/prices', {
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
  }),
  endpoint('create_stock_cycle_count', 'Založí přípravu cyklické inventury',
    'Založí přípravu cyklické inventury.',
    '/stock/cycle-counts', {
    method: 'POST',
    body: {
      warehouse_id: { type: 'integer', description: 'ID skladu.', minimum: 1 },
      location_id: { type: ['integer', 'null'], description: 'ID skladové lokace.', minimum: 1 },
      category_id: {
        type: ['integer', 'null'],
        description: 'Rozsah inventury: kategorie firmy včetně všech podkategorií. Bez `item_ids` zahrne karty kategorie, které se na skladu někdy pohnuly; s `item_ids` je zúží na karty z kategorie. Uzávěrka mění jen řádky inventury. Detail i seznam vrací `category_id` a `category_name`.',
        minimum: 1,
      },
      take_date: { type: 'string', description: 'Datum cyklické inventury.', format: 'date' },
      item_ids: {
        type: 'array',
        description: 'ID skladových karet, které se mají zahrnout do inventury.',
        maxItems: 30000,
        items: { type: 'integer', description: 'ID skladové karty.', minimum: 1 },
      },
      note: { type: ['string', 'null'], description: 'Volitelná poznámka.' },
    },
    required: ['warehouse_id', 'take_date'],
  }),
  endpoint('save_stock_cycle_count_quantities', 'Uloží zjištěné počty cyklické inventury',
    'Uloží množství nebo cenu přebytku u zadaných řádků otevřené cyklické inventury. Vynechané hodnoty se zachovají.',
    '/stock/cycle-counts/{id}', {
    method: 'PUT',
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
    body: {
      lines: {
        type: 'array',
        description: 'Řádky inventury, u kterých se má uložit napočítané množství nebo cena přebytku.',
        items: {
          type: 'object',
          description: 'Výsledek sčítání pro jeden existující řádek inventury.',
          properties: {
            id: { type: 'integer', description: 'ID záznamu.', minimum: 1 },
            counted_qty: { type: ['string', 'null'], description: 'Skutečně spočítané množství. Prázdná hodnota označuje nespočítaný řádek.' },
            surplus_unit_cost: { type: ['string', 'null'], description: 'Jednotková pořizovací cena pro případný přebytek.' },
          },
          additionalProperties: false,
          required: ['id'],
        },
      },
    },
    required: ['lines'],
  }),
  endpoint('close_stock_cycle_count', 'Uzavřít cyklickou inventuru a zaúčtovat rozdíly',
    'Uzavře cyklickou inventuru a zaúčtuje rozdíly. Zohlední skladové pohyby, které proběhly po sčítání. Pro provedení je potřeba confirm: true.',
    '/stock/cycle-counts/{id}/close', {
    method: 'POST',
    confirm: true,
    preview: '/stock/cycle-counts/{id}',
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
  }),
  endpoint('create_invoice_from_stock_receipt', 'Koncept vydané faktury z příjemky',
    'Koncept vydané faktury z příjemky. Z řádků zaúčtované příjemky založí koncept vydané faktury pro odběratele.',
    '/stock/documents/{id}/invoice', {
    method: 'POST',
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
    body: {
      client_id: { type: 'integer', description: 'Odběratel.', minimum: 1 },
      price_level_id: { type: ['integer', 'null'], description: 'Cenová hladina dokladu. Přebije hladinu odběratele.', minimum: 1 },
      lines: {
        type: 'array',
        description: 'Vybrané řádky příjemky. Bez klíče všechny.',
        minItems: 1,
        items: {
          type: 'object',
          description: 'Zdrojový řádek příjemky pro vydanou fakturu.',
          properties: {
            line_id: { type: 'integer', description: '`lines[].id` z detailu příjemky.', minimum: 1 },
            manual_price: { type: 'boolean', description: 'Cenu zadá člověk v editoru. Cena 0 a označený řádek.', default: false },
          },
          additionalProperties: false,
          required: ['line_id'],
        },
      },
      allow_duplicate: { type: 'boolean', description: 'Povolí založení faktury i z řádků, které už byly fakturovány.', default: false },
    },
    required: ['client_id'],
  }),
  endpoint('download_stock_document_pdf', 'Tisk skladového dokladu (PDF)',
    'Tisk skladového dokladu (PDF). PDF skladového dokladu (PRI/VYD/PRE) vč. hlavičky, řádků a celkové hodnoty.',
    '/stock/documents/{id}/pdf', {
    file: true,
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
  }),
  endpoint('dispatch_stock_shipment', 'Expedice zásilky',
    'Expedice zásilky. Pro provedení je potřeba confirm: true.',
    '/stock/fulfillment/shipments/{shipment_id}/dispatch', {
    method: 'POST',
    confirm: true,
    params: { shipment_id: { type: 'integer', description: 'ID zásilky.', minimum: 1 } },
  }),
  endpoint('receive_stock_shipment_return', 'Příjem vratky zásilky',
    'Příjem vratky zásilky. Pro provedení je potřeba confirm: true.',
    '/stock/fulfillment/shipments/{shipment_id}/returns', {
    method: 'POST',
    confirm: true,
    params: { shipment_id: { type: 'integer', description: 'ID zásilky.', minimum: 1 } },
    body: {
      disposition: { type: 'string', description: 'Jak naložit s vráceným zbožím: vrátit do prodeje (`sellable`), přesunout do karantény (`quarantine`) nebo vyřadit (`scrap`).', enum: ['sellable', 'quarantine', 'scrap'] },
      warehouse_id: { type: ['integer', 'null'], description: 'ID skladu.', minimum: 1 },
      note: { type: ['string', 'null'], description: 'Volitelná poznámka.', maxLength: 500 },
      items: {
        type: 'array',
        description: 'Položky zásilky, které se fyzicky vracejí.',
        minItems: 1,
        items: {
          type: 'object',
          description: 'Jedna vrácená položka zásilky včetně množství a případného rozpisu podle šarží či sériových čísel.',
          properties: {
            shipment_item_id: { type: 'integer', description: 'ID položky zásilky.', minimum: 1 },
            quantity: { type: 'string', description: 'Množství v měrné jednotce položky.', pattern: '^-?\\d+(\\.\\d+)?$' },
            tracking_allocations: {
              type: 'array',
              description: 'Rozpis množství podle šarží, sériových čísel a skladových lokací.',
              items: {
                type: 'object',
                description: 'Příjem může založit identitu pomocí čísla série nebo kódu šarže. Výdej a převod používají existující identitu. Sériový kus má vždy quantity 1.000.',
                properties: {
                  stock_tracking_unit_id: { type: 'integer', description: 'ID existující šarže nebo sériového čísla.', minimum: 1 },
                  quantity: { type: 'string', description: 'Množství přidělené této šarži, sériovému číslu nebo lokaci.', pattern: '^\\d+(\\.\\d{1,3})?$' },
                  unit_code: { type: 'string', description: 'Kód měrné nebo balicí jednotky.', maxLength: 20 },
                  serial_number: { type: ['string', 'null'], description: 'Sériové číslo konkrétního kusu.', maxLength: 184 },
                  lot_code: { type: ['string', 'null'], description: 'Kód šarže.', maxLength: 100 },
                  expires_on: { type: ['string', 'null'], description: 'Datum spotřeby šarže.', format: 'date' },
                  location_id: { type: ['integer', 'null'], description: 'ID skladové lokace.', minimum: 1 },
                  location_to_id: { type: ['integer', 'null'], description: 'ID cílové skladové lokace.', minimum: 1 },
                },
                additionalProperties: false,
                required: ['quantity'],
              },
            },
          },
          additionalProperties: false,
          required: ['shipment_item_id', 'quantity'],
        },
      },
    },
    required: ['disposition', 'items'],
  }),
  endpoint('list_stock_fulfillment_tasks', 'Historie vychystávacích úloh',
    'Historie vychystávacích úloh. Klientské role vidí provozní identifikátory, kusy a doručovací údaje; nákupní ocenění a obchodní podrobnosti zdroje se vynechávají.',
    '/stock/fulfillment/tasks', {
    query: { limit: { type: 'integer', description: 'Nejvyšší počet záznamů.', minimum: 1, maximum: 500, default: 100 } },
  }),
  endpoint('create_stock_fulfillment_task', 'Vytvoření vychystávací úlohy',
    'Vytvoření vychystávací úlohy.',
    '/stock/fulfillment/tasks', {
    method: 'POST',
    body: {
      source_type: { type: 'string', description: 'Druh dokladu, ze kterého vychystávací úloha vzniká.', enum: ['stock_issue_draft', 'sales_order'] },
      source_id: { type: 'string', description: 'ID zdrojového záznamu.', minLength: 1, maxLength: 191 },
    },
    required: ['source_id'],
  }),
  endpoint('get_stock_fulfillment_task', 'Detail vychystávací úlohy',
    'Detail vychystávací úlohy. Klientské role vidí provozní identifikátory, kusy a doručovací údaje; nákupní ocenění a obchodní podrobnosti zdroje se vynechávají.',
    '/stock/fulfillment/tasks/{id}', {
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
  }),
  endpoint('scan_stock_fulfillment_item', 'Sken položky při vychystávání',
    'Sken položky při vychystávání.',
    '/stock/fulfillment/tasks/{id}/scan', {
    method: 'POST',
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
    body: {
      client_operation_id: { type: 'string', description: 'ID operace skenování. Při opakování stejného skenu použijte stejnou hodnotu.', pattern: '^[A-Za-z0-9._:-]+$', maxLength: 64 },
      code: { type: 'string', description: 'Naskenovaný kód položky nebo jejího balení.', minLength: 1 },
      quantity: { type: 'string', description: 'Množství v měrné jednotce položky.', pattern: '^-?\\d+(\\.\\d+)?$' },
      override: { type: 'boolean', description: 'Při `true` požaduje ruční potvrzení odchylky při vychystávání.' },
      override_reason: { type: 'string', description: 'Důvod ručního potvrzení odchylky při vychystání.' },
      task_line_id: { type: 'integer', description: 'ID řádku vychystávací úlohy.', minimum: 1 },
    },
    required: ['client_operation_id', 'code'],
  }),
  endpoint('pack_stock_shipment', 'Zabalení zásilky',
    'Zabalení zásilky.',
    '/stock/fulfillment/tasks/{id}/shipments', {
    method: 'POST',
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
    body: {
      carrier: { type: 'string', description: 'Název dopravce.', minLength: 1, maxLength: 100 },
      tracking_number: { type: 'string', description: 'Číslo zásilky u dopravce.', minLength: 1, maxLength: 150 },
      items: {
        type: 'array',
        description: 'Vychystané položky, které se vloží do zásilky.',
        minItems: 1,
        items: {
          type: 'object',
          description: 'Jeden řádek vychystávací úlohy a množství zabalené do zásilky.',
          properties: {
            task_line_id: { type: 'integer', description: 'ID řádku vychystávací úlohy.', minimum: 1 },
            quantity: { type: 'string', description: 'Množství v měrné jednotce položky.', pattern: '^-?\\d+(\\.\\d+)?$' },
            tracking_allocations: {
              type: 'array',
              description: 'Rozpis množství podle šarží, sériových čísel a skladových lokací.',
              items: {
                type: 'object',
                description: 'Příjem může založit identitu pomocí čísla série nebo kódu šarže. Výdej a převod používají existující identitu. Sériový kus má vždy quantity 1.000.',
                properties: {
                  stock_tracking_unit_id: { type: 'integer', description: 'ID existující šarže nebo sériového čísla.', minimum: 1 },
                  quantity: { type: 'string', description: 'Množství přidělené této šarži, sériovému číslu nebo lokaci.', pattern: '^\\d+(\\.\\d{1,3})?$' },
                  unit_code: { type: 'string', description: 'Kód měrné nebo balicí jednotky.', maxLength: 20 },
                  serial_number: { type: ['string', 'null'], description: 'Sériové číslo konkrétního kusu.', maxLength: 184 },
                  lot_code: { type: ['string', 'null'], description: 'Kód šarže.', maxLength: 100 },
                  expires_on: { type: ['string', 'null'], description: 'Datum spotřeby šarže.', format: 'date' },
                  location_id: { type: ['integer', 'null'], description: 'ID skladové lokace.', minimum: 1 },
                  location_to_id: { type: ['integer', 'null'], description: 'ID cílové skladové lokace.', minimum: 1 },
                },
                additionalProperties: false,
                required: ['quantity'],
              },
            },
          },
          additionalProperties: false,
          required: ['task_line_id', 'quantity'],
        },
      },
    },
    required: ['carrier', 'tracking_number', 'items'],
  }),
  endpoint('list_stock_item_templates', 'Šablony skladových karet',
    'Šablony skladových karet.',
    '/stock/item-templates'),
  endpoint('delete_stock_item_template', 'Smazání šablony skladové karty',
    'Smazání šablony skladové karty. Pro provedení je potřeba confirm: true.',
    '/stock/item-templates/{template_id}', {
    method: 'DELETE',
    confirm: true,
    preview: previewRecord('/stock/item-templates', 'template_id'),
    params: { template_id: { type: 'integer', description: 'ID šablony.', minimum: 1 } },
    query: { row_version: { type: 'integer', description: 'Aktuální verze záznamu z jeho detailu. U změny musí odpovídat uložené verzi.', minimum: 1 } },
    required: ['row_version'],
  }),
  endpoint('create_stock_item_from_template', 'Vytvoření skladové karty ze šablony',
    'Vytvoření skladové karty ze šablony. Pro provedení je potřeba confirm: true.',
    '/stock/item-templates/{template_id}/apply', {
    method: 'POST',
    confirm: true,
    preview: previewRecord('/stock/item-templates', 'template_id'),
    params: { template_id: { type: 'integer', description: 'ID šablony.', minimum: 1 } },
    body: {
      sku: { type: 'string', description: 'Jedinečný skladový kód nové karty (SKU).' },
      name: { type: 'string', description: 'Název.' },
      row_version: { type: 'integer', description: 'Aktuální verze záznamu z jeho detailu. U změny musí odpovídat uložené verzi.', minimum: 1 },
    },
    required: ['sku', 'name', 'row_version'],
  }),
  endpoint('replace_stock_item_customer_prices', 'Nahradí individuální ceny zákazníků na skladové kartě',
    'Nahradí všechny dosavadní individuální ceny zákazníků na skladové kartě. Pro provedení je potřeba confirm: true.',
    '/stock/items/{id}/customer-prices', {
    method: 'PUT',
    arrayBody: 'prices',
    confirm: true,
    preview: '/stock/items/{id}/customer-prices',
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
    body: {
      prices: {
        type: 'array',
        description: 'Úplný seznam individuálních cen a slev zákazníků této karty.',
        maxItems: 500,
        items: {
          type: 'object',
          description: 'Individuální cena nebo sleva jednoho zákazníka v jedné měně.',
          properties: {
            client_id: { type: 'integer', description: 'ID obchodního partnera.', minimum: 1 },
            currency_code: { type: 'string', description: 'Třípísmenný kód měny ISO 4217, například CZK nebo EUR.', minLength: 3, maxLength: 3 },
            price_type: { type: 'string', description: 'Pevná cena (`fixed`) nebo procentní sleva (`discount_pct`).', enum: ['fixed', 'discount_pct'] },
            fixed_price: {
              type: ['string', 'number', 'null'],
              description: 'Povinné pro fixed; ≥ 0, nejvýš 6 desetinných míst, za základní jednotku bez DPH.',
            },
            discount_pct: { type: ['string', 'number', 'null'], description: 'Povinné pro discount_pct; 0–100, nejvýš 3 desetinná místa.' },
            valid_from: { type: ['string', 'null'], description: 'První den platnosti včetně. `null` znamená platnost bez počátečního omezení.', format: 'date' },
            valid_to: { type: ['string', 'null'], description: 'Poslední den platnosti včetně. `null` znamená platnost bez koncového omezení.', format: 'date' },
            note: { type: ['string', 'null'], description: 'Volitelná poznámka.', maxLength: 255 },
          },
          additionalProperties: false,
          required: ['client_id', 'currency_code', 'price_type'],
        },
      },
    },
    required: ['prices'],
  }),
  endpoint('get_stock_item_dimensions', 'Výchozí dimenze produktu (skladové karty)',
    'Výchozí dimenze produktu (skladové karty). Hodnoty dimenzí, které dostane položka dokladu s touto kartou, pokud je sama nemá.',
    '/stock/items/{id}/dimensions', {
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
  }),
  endpoint('duplicate_stock_item', 'Kopie skladové karty',
    'Kopie skladové karty.',
    '/stock/items/{id}/duplicate', {
    method: 'POST',
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
    body: {
      sku: { type: 'string', description: 'Jedinečný skladový kód nové karty (SKU).' },
      name: { type: 'string', description: 'Název.' },
      row_version: { type: 'integer', description: 'Aktuální verze záznamu z jeho detailu. U změny musí odpovídat uložené verzi.' },
      sections: {
        type: 'array',
        description: 'Seznam částí skladové karty, které se mají převzít.',
        items: {
          type: 'string',
          description: 'Část skladové karty, například základní údaje (`core`), překlady (`i18n`) nebo ceny (`prices`).',
          enum: ['core', 'product', 'i18n', 'categories', 'tags', 'attributes', 'fees', 'prices', 'vendors'],
        },
      },
    },
    required: ['sku', 'name', 'row_version', 'sections'],
  }),
  endpoint('set_stock_item_lifecycle', 'Změna životního cyklu skladové karty',
    'Změna životního cyklu skladové karty. Pro provedení je potřeba confirm: true.',
    '/stock/items/{id}/lifecycle', {
    method: 'POST',
    confirm: true,
    preview: '/stock/items/{id}',
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
    body: {
      status: { type: 'string', description: 'Stav záznamu.', enum: ['draft', 'ready', 'retired'] },
      row_version: { type: 'integer', description: 'Aktuální verze záznamu z jeho detailu. U změny musí odpovídat uložené verzi.', minimum: 1 },
    },
    required: ['status', 'row_version'],
  }),
  endpoint('set_stock_item_packaging', 'Uloží balení skladové karty',
    'Uloží balení skladové karty. Kód balení musí být v aktivním číselníku balení firmy, nebo už na kartě být. Pro provedení je potřeba confirm: true.',
    '/stock/items/{id}/packaging', {
    method: 'PUT',
    confirm: true,
    preview: '/stock/items/{id}/packaging',
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
    body: {
      default_sale_unit: { type: ['string', 'null'], description: 'Kód balení z `units`; null = základní jednotka.' },
      units: {
        type: 'array',
        description: 'Úplný seznam balení nabízených u karty.',
        maxItems: 100,
        items: {
          type: 'object',
          description: 'Jedno balení včetně převodu na základní jednotku a případného EAN.',
          properties: {
            unit_code: { type: 'string', description: 'Kód měrné nebo balicí jednotky.', maxLength: 20 },
            factor: {
              type: ['string', 'number'],
              description: 'Kladný poměr, nejvýš 3 desetinná místa. Shoduje-li se se zobrazením stávajícího zlomku, zlomek se zachová.',
            },
            numerator: { type: 'integer', description: 'Přesný zlomek místo `factor`.', minimum: 1, maximum: 1000000 },
            denominator: { type: 'integer', description: 'Jmenovatel převodního poměru k základní jednotce.', minimum: 1, maximum: 1000000 },
            ean: { type: ['string', 'null'], description: 'Čárový kód EAN.', maxLength: 20 },
          },
          additionalProperties: false,
          required: ['unit_code'],
        },
      },
    },
    required: ['units'],
  }),
  endpoint('get_stock_item_posting_defaults', 'Výchozí účet a dimenze položky z produktu',
    'Výchozí účet a dimenze položky z produktu. Účet výnosů / nákladů a dimenze, které editor dokladu předvyplní při výběru karty a které zaúčtování použije u položky bez vlastního účtu či dimenze.',
    '/stock/items/{id}/posting-defaults', {
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
  }),
  endpoint('update_stock_item_price_level_rules', 'Výjimky produktu v cenových hladinách',
    'Výjimky produktu v cenových hladinách. Spravuje jen pravidla typu `product` této karty; pravidla kategorií a výrobců zůstanou beze změny. Pro provedení je potřeba confirm: true.',
    '/stock/items/{id}/price-levels', {
    method: 'PUT',
    arrayBody: 'rules',
    confirm: true,
    preview: '/stock/items/{id}/price-levels',
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
    body: {
      rules: {
        type: 'array',
        description: 'Změny cenových výjimek této skladové karty podle cenových hladin.',
        maxItems: 200,
        items: {
          type: 'object',
          description: 'Výjimka pro tuto kartu v jedné cenové hladině.',
          properties: {
            price_level_id: { type: 'integer', description: 'ID cenové hladiny.', minimum: 1 },
            remove: { type: 'boolean', description: 'true = odebrat výjimku (viz popis operace).' },
            rule_type: { type: 'string', description: 'Procentní sleva (`discount_pct`) nebo pevná cena (`fixed`).', enum: ['discount_pct', 'fixed'] },
            discount_pct: {
              type: ['string', 'number', 'null'],
              description: 'Sleva v %, záporná hodnota je přirážka; −999,999 až 100, nejvýš 3 desetinná místa.',
            },
            fixed_price: { type: ['string', 'number', 'null'], description: 'Pevná jednotková cena bez DPH ve zvolené měně.' },
            currency_code: { type: ['string', 'null'], description: 'Kód měny ISO 4217. U pevné ceny je povinný.', minLength: 3, maxLength: 3 },
            priority: { type: 'integer', description: 'Bez klíče zůstane priorita stávající výjimky (jinak 0).' },
          },
          additionalProperties: false,
          required: ['price_level_id'],
        },
      },
    },
    required: ['rules'],
  }),
  endpoint('save_stock_item_template', 'Uložení skladové karty jako šablony',
    'Uložení skladové karty jako šablony.',
    '/stock/items/{id}/templates', {
    method: 'POST',
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
    body: {
      name: { type: 'string', description: 'Název.', minLength: 1, maxLength: 120 },
      sections: {
        type: 'array',
        description: 'Části skladové karty, které se mají uložit do šablony.',
        items: {
          type: 'string',
          description: 'Část skladové karty, například základní údaje (`core`), překlady (`i18n`) nebo ceny (`prices`).',
          enum: ['core', 'product', 'i18n', 'categories', 'tags', 'attributes', 'fees', 'prices', 'vendors'],
        },
      },
      row_version: { type: 'integer', description: 'Aktuální verze záznamu z jeho detailu. U změny musí odpovídat uložené verzi.', minimum: 1 },
    },
    required: ['name', 'sections', 'row_version'],
  }),
  endpoint('list_invoice_item_tracking_choices', 'Nabídka sériových čísel a šarží pro řádek faktury',
    'Nabídka sériových čísel a šarží pro řádek faktury. Kusy karty skladem ve skladu `warehouse_id`, sečtené přes umístění (faktura umístění neukládá), bez historie pohybů.',
    '/stock/items/{id}/tracking-choices', {
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
    query: {
      warehouse_id: { type: 'integer', description: 'ID skladu.', minimum: 1 },
      invoice_id: { type: 'integer', description: 'ID vydané faktury.', minimum: 1 },
    },
  }),
  endpoint('list_stock_item_lots', 'Šarže skladové karty po stránkách',
    'Šarže skladové karty po stránkách. Kmen šarží karty (id, kód, datum spotřeby), bez množství, pohybů a historie, seřazený podle kódu a data.',
    '/stock/items/{id}/tracking-units', {
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
    query: {
      q: {
        type: 'string',
        description: 'Hledání v kódu šarže (část kódu, bez ohledu na velikost písmen a diakritiku).',
        maxLength: 100,
      },
      page: { type: 'integer', description: 'Číslo stránky od 1.', minimum: 1, default: 1 },
      per_page: { type: 'integer', description: 'Počet záznamů na stránce.', minimum: 5, maximum: 200, default: 50 },
    },
  }),
  endpoint('update_stock_item_lot', 'Oprava kódu šarže a data spotřeby',
    'Oprava kódu šarže a data spotřeby. Přepíše kód a datum spotřeby existující šarže karty (sériové číslo opravit nejde).',
    '/stock/items/{id}/tracking-units/{unit_id}', {
    method: 'PUT',
    confirm: true,
    preview: async (c, a, tool) => {
      const path = `/stock/items/${seg(a.id)}/tracking-units`;
      let page = 1;
      let pages;
      do {
        const result = await c.get(path, { page, per_page: 200 }, tool);
        const unit = result.data.find((row) => Number(row.id) === a.unit_id);
        if (unit) return unit;
        pages = result.meta.pages;
        page += 1;
      } while (page <= pages);
      throw new Error('Šarže s uvedeným ID na skladové kartě nebyla nalezena.');
    },
    params: {
      id: { type: 'integer', description: 'ID záznamu.', minimum: 1 },
      unit_id: { type: 'integer', description: 'ID šarže ze seznamu šarží skladové karty.', minimum: 1 },
    },
    body: {
      lot_code: { type: 'string', description: 'Nový kód šarže; bez klíče zůstane stávající.', minLength: 1, maxLength: 100 },
      expires_on: {
        type: ['string', 'null'],
        description: 'Nové datum spotřeby; bez klíče zůstane stávající, `null` ho smaže.',
        format: 'date',
      },
    },
  }),
  endpoint('replace_stock_item_unit_conversions', 'Nahradí převodní jednotky skladové karty',
    'Nahradí převodní jednotky skladové karty. Pro provedení je potřeba confirm: true.',
    '/stock/items/{id}/units', {
    method: 'PUT',
    confirm: true,
    preview: '/stock/items/{id}',
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
    body: {
      units: {
        type: 'array',
        description: 'Úplný seznam jednotek a jejich převodů na základní měrnou jednotku karty.',
        items: {
          type: 'object',
          description: 'Přesný racionální převod na základní jednotku numerator/denominator bez float zaokrouhlení.',
          properties: {
            unit_code: { type: 'string', description: 'Kód měrné nebo balicí jednotky.', maxLength: 20 },
            numerator: { type: 'integer', description: 'Čitatel převodního poměru k základní jednotce.', minimum: 1, maximum: 1000000 },
            denominator: { type: 'integer', description: 'Jmenovatel převodního poměru k základní jednotce.', minimum: 1, maximum: 1000000 },
          },
          additionalProperties: false,
          required: ['unit_code', 'numerator', 'denominator'],
        },
      },
    },
    required: ['units'],
  }),
  endpoint('create_stock_location', 'Nová skladová lokace',
    'Nová skladová lokace.',
    '/stock/locations', {
    method: 'POST',
    body: {
      warehouse_id: { type: 'integer', description: 'ID skladu.', minimum: 1 },
      code: { type: 'string', description: 'Kód v číselníku.', maxLength: 50 },
      name: { type: 'string', description: 'Název.', maxLength: 100 },
      is_active: { type: 'boolean', description: 'Zda je záznam aktivní a lze jej běžně používat.', default: true },
    },
    required: ['warehouse_id', 'code', 'name'],
  }),
  endpoint('update_stock_location', 'Úprava skladové lokace',
    'Úprava skladové lokace.',
    '/stock/locations/{id}', {
    method: 'PUT',
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
    body: {
      warehouse_id: { type: 'integer', description: 'ID skladu.', minimum: 1 },
      code: { type: 'string', description: 'Kód v číselníku.', maxLength: 50 },
      name: { type: 'string', description: 'Název.', maxLength: 100 },
      is_active: { type: 'boolean', description: 'Zda je záznam aktivní a lze jej běžně používat.', default: true },
    },
    required: ['warehouse_id', 'code', 'name'],
  }),
  endpoint('download_stock_purchase_order_pdf', 'PDF objednávky',
    'PDF objednávky.',
    '/stock/purchase-orders/{id}/pdf', {
    file: true,
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
  }),
  endpoint('list_purchase_order_receipts', 'Příjemky k objednávce',
    'Příjemky k objednávce.',
    '/stock/purchase-orders/{id}/receipts', {
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
  }),
  endpoint('create_stock_sales_order', 'Vytvoření prodejní objednávky',
    'Vytvoření prodejní objednávky.',
    '/stock/sales-orders', {
    method: 'POST',
    body: {
      client_id: { type: 'integer', description: 'ID obchodního partnera.', minimum: 1 },
      currency_id: { type: 'integer', description: 'ID měny.', minimum: 1 },
      order_number: { type: 'string', description: 'Vlastní číslo prodejní objednávky.' },
      allocation_policy: { type: 'string', description: '`all_or_nothing` rezervuje jen při dostatečné zásobě pro celou objednávku, `partial` dovolí částečnou rezervaci.', enum: ['all_or_nothing', 'partial'] },
      prices_include_vat: { type: 'boolean', description: 'Při `true` jsou jednotkové ceny zadány včetně DPH.' },
      exchange_rate: { type: ['string', 'null'], description: 'Kurz měny objednávky vůči koruně.' },
      reservation_expires_at: { type: ['string', 'null'], description: 'Datum a čas, do kdy má platit rezervace zásob.' },
      row_version: { type: 'integer', description: 'Verze objednávky. Při zakládání nové objednávky ji lze vynechat.' },
      lines: {
        type: 'array',
        description: 'Seznam položek prodejní objednávky.',
        items: {
          type: 'object',
          description: 'Jedna skladová nebo textová položka prodejní objednávky.',
          properties: {
            line_uuid: { type: 'string', description: 'UUID řádku prodejní objednávky.' },
            stock_item_id: { type: ['integer', 'null'], description: 'ID skladové karty.', minimum: 1 },
            warehouse_id: { type: ['integer', 'null'], description: 'ID skladu.', minimum: 1 },
            description: { type: 'string', description: 'Text položky prodejní objednávky.' },
            unit: { type: 'string', description: 'Kód měrné jednotky, například `ks`.' },
            quantity: { type: 'string', description: 'Množství v měrné jednotce položky.' },
            unit_price: { type: 'string', description: 'Cena za měrnou jednotku. Zahrnutí DPH určuje `prices_include_vat`.' },
            discount_percent: { type: 'string', description: 'Procentní sleva z jednotkové ceny řádku.' },
            vat_rate_id: { type: 'integer', description: 'ID sazby DPH.', minimum: 1 },
          },
          additionalProperties: false,
          required: ['quantity', 'unit_price', 'vat_rate_id'],
        },
      },
    },
    required: ['client_id', 'currency_id', 'allocation_policy', 'prices_include_vat', 'lines'],
  }),
  endpoint('update_stock_sales_order', 'Úprava prodejní objednávky',
    'Upraví koncept prodejní objednávky. Vynechaná pole se zachovají. Číslo objednávky nelze změnit.',
    '/stock/sales-orders/{id}', {
    method: 'PUT',
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
    body: {
      client_id: { type: 'integer', description: 'ID obchodního partnera.', minimum: 1 },
      currency_id: { type: 'integer', description: 'ID měny.', minimum: 1 },
      allocation_policy: { type: 'string', description: '`all_or_nothing` rezervuje jen při dostatečné zásobě pro celou objednávku, `partial` dovolí částečnou rezervaci.', enum: ['all_or_nothing', 'partial'] },
      prices_include_vat: { type: 'boolean', description: 'Při `true` jsou jednotkové ceny zadány včetně DPH.' },
      exchange_rate: { type: ['string', 'null'], description: 'Kurz měny objednávky vůči koruně.' },
      reservation_expires_at: { type: ['string', 'null'], description: 'Datum a čas, do kdy má platit rezervace zásob.' },
      row_version: { type: 'integer', description: 'Aktuální verze záznamu z jeho detailu. U změny musí odpovídat uložené verzi.' },
      lines: {
        type: 'array',
        description: 'Úplný seznam položek po úpravě prodejní objednávky.',
        items: {
          type: 'object',
          description: 'Jedna skladová nebo textová položka prodejní objednávky.',
          properties: {
            line_uuid: { type: 'string', description: 'UUID řádku prodejní objednávky.' },
            stock_item_id: { type: ['integer', 'null'], description: 'ID skladové karty.', minimum: 1 },
            warehouse_id: { type: ['integer', 'null'], description: 'ID skladu.', minimum: 1 },
            description: { type: 'string', description: 'Text položky prodejní objednávky.' },
            unit: { type: 'string', description: 'Kód měrné jednotky, například `ks`.' },
            quantity: { type: 'string', description: 'Množství v měrné jednotce položky.' },
            unit_price: { type: 'string', description: 'Cena za měrnou jednotku. Zahrnutí DPH určuje `prices_include_vat`.' },
            discount_percent: { type: 'string', description: 'Procentní sleva z jednotkové ceny řádku.' },
            vat_rate_id: { type: 'integer', description: 'ID sazby DPH.', minimum: 1 },
          },
          additionalProperties: false,
          required: ['quantity', 'unit_price', 'vat_rate_id'],
        },
      },
    },
    required: ['row_version'],
  }),
  endpoint('cancel_stock_sales_order', 'Zrušení objednávky a uvolnění rezervací',
    'Zrušení objednávky a uvolnění rezervací. Pro provedení je potřeba confirm: true.',
    '/stock/sales-orders/{id}/cancel', {
    method: 'POST',
    confirm: true,
    preview: '/stock/sales-orders/{id}',
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
    body: { idempotency_key: { type: 'string', description: 'Vlastní identifikátor požadavku. Při opakování stejné žádosti použijte stejnou hodnotu.', minLength: 1, maxLength: 191 } },
    required: ['idempotency_key'],
  }),
  endpoint('confirm_stock_sales_order', 'Potvrzení objednávky a rezervace zásob',
    'Potvrzení objednávky a rezervace zásob. Pro provedení je potřeba confirm: true.',
    '/stock/sales-orders/{id}/confirm', {
    method: 'POST',
    confirm: true,
    preview: '/stock/sales-orders/{id}',
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
    body: { idempotency_key: { type: 'string', description: 'Vlastní identifikátor požadavku. Při opakování stejné žádosti použijte stejnou hodnotu.', minLength: 1, maxLength: 191 } },
    required: ['idempotency_key'],
  }),
  endpoint('create_invoice_from_stock_sales_order', 'Vytvoření konceptu faktury z objednávky',
    'Vytvoření konceptu faktury z objednávky.',
    '/stock/sales-orders/{id}/invoice', {
    method: 'POST',
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
    body: { idempotency_key: { type: 'string', description: 'Vlastní identifikátor požadavku. Při opakování stejné žádosti použijte stejnou hodnotu.', minLength: 1, maxLength: 191 } },
    required: ['idempotency_key'],
  }),
  endpoint('request_stock_sales_order_return', 'Požadavek na vratku objednávky',
    'Požadavek na vratku objednávky. Pro provedení je potřeba confirm: true.',
    '/stock/sales-orders/{id}/returns', {
    method: 'POST',
    confirm: true,
    preview: '/stock/sales-orders/{id}',
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
    body: {
      commercial_resolution: { type: 'string', description: 'Finanční vyřízení vratky: bez změny (`none`), dobropis (`credit_note`) nebo vrácení platby (`refund`).', enum: ['none', 'credit_note', 'refund'] },
      physical_resolution: { type: 'string', description: 'Nakládání se zbožím: bez pohybu (`none`) nebo vrácení na sklad (`return_to_stock`).', enum: ['none', 'return_to_stock'] },
      lines: {
        type: 'array',
        description: 'Řádky prodejní objednávky, které se mají vrátit.',
        minItems: 1,
        items: {
          type: 'object',
          description: 'Položka původní objednávky a vracené množství.',
          properties: {
            line_uuid: { type: 'string', description: 'UUID řádku prodejní objednávky.' },
            quantity: { type: 'string', description: 'Množství, které se má z řádku vrátit.', pattern: '^-?\\d+(\\.\\d+)?$' },
          },
          additionalProperties: false,
          required: ['line_uuid', 'quantity'],
        },
      },
    },
    required: ['lines'],
  }),
  endpoint('list_stock_sets', 'Seznam sad',
    'Seznam sad. Sady (virtuální sety) firmy s definicí složení.',
    '/stock/sets', {
    query: {
      q: { type: 'string', description: 'Hledání v SKU a názvu karty sady.' },
      sku: { type: 'string', description: 'Přesné SKU karty sady.' },
      active: { type: 'boolean', description: 'Aktivní.' },
      updated_since: { type: 'string', description: 'Jen sady s definicí změněnou od daného data (`YYYY-MM-DD`) nebo času (ISO 8601).' },
      page: { type: 'integer', description: 'Číslo stránky od 1.', default: 1, minimum: 1 },
      per_page: { type: 'integer', description: 'Počet záznamů na stránce.', default: 50, minimum: 5, maximum: 200 },
    },
  }),
  endpoint('create_stock_set', 'Nová sada',
    'Nová sada. Založí v jedné transakci kartu sady (bez skladové zásoby) a její definici.',
    '/stock/sets', {
    method: 'POST',
    body: {
      sku: { type: 'string', description: 'Kód karty sady; musí být ve firmě jedinečný.', maxLength: 50 },
      name: { type: 'string', description: 'Název.', maxLength: 255 },
      unit: { type: 'string', description: 'Kód měrné jednotky, například `ks`.', maxLength: 20, default: 'ks' },
      item_type: { type: 'string', description: 'Druh skladové karty sady: obchodní zboží (`goods`) nebo vlastní výrobek (`product`).', enum: ['goods', 'product'], default: 'goods' },
      vat_rate_id: { type: ['integer', 'null'], description: 'ID sazby DPH.', minimum: 1 },
      ean: { type: ['string', 'null'], description: 'Čárový kód EAN.', maxLength: 50 },
      note: { type: ['string', 'null'], description: 'Volitelná poznámka.' },
      is_active: { type: 'boolean', description: 'Zda je záznam aktivní a lze jej běžně používat.', default: true },
      definition: {
        type: 'object',
        description: 'Složení sady. Musí obsahovat aspoň jednu komponentu nebo skupinu; nejvýše 100 komponent a 20 skupin. Komponenty musí být aktivní karty téže firmy. Komponentou smí být i jiná sada (nejvýše 12 úrovní), cyklus se odmítne (`set_cycle`).',
        properties: {
          components: {
            type: 'array',
            description: 'Pevné komponenty, které jsou součástí každé sady.',
            maxItems: 100,
            items: {
              type: 'object',
              description: 'Pevná komponenta sady. Kartu určuje buď `item_id`, nebo `sku` (jen v požadavku; odpověď vrací vždy `item_id`).',
              properties: {
                item_id: { type: 'integer', description: 'ID skladové karty.', minimum: 1 },
                sku: {
                  type: 'string',
                  description: 'Jen v požadavku, místo `item_id`. Hledá se ve firmě požadavku.',
                  maxLength: 50,
                },
                quantity: {
                  type: 'string',
                  description: 'Kladné množství komponenty na jednu sadu (max 3 desetinná místa).',
                  pattern: '^\\d{1,11}(\\.\\d{1,3})?$',
                },
              },
              additionalProperties: false,
              required: ['quantity'],
            },
          },
          groups: {
            type: 'array',
            description: 'Skupiny volitelných komponent, ze kterých zákazník vybírá.',
            maxItems: 20,
            items: {
              type: 'object',
              description: 'Volitelná skupina komponent (zákazník vybírá `min` až `max` voleb).',
              properties: {
                code: { type: 'string', description: 'Kód skupiny volitelných komponent.', pattern: '^[a-zA-Z0-9_-]{1,50}$' },
                name: { type: 'string', description: 'Název.', maxLength: 150 },
                min: { type: 'integer', description: 'Nejmenší počet voleb v této skupině.', minimum: 0, default: 0 },
                max: { type: 'integer', description: 'Největší počet voleb v této skupině.', minimum: 1, default: 1 },
                options: {
                  type: 'array',
                  description: 'Dostupné volby komponent v této skupině.',
                  maxItems: 50,
                  items: {
                    type: 'object',
                    description: 'Jedna volitelná komponenta sady.',
                    properties: {
                      code: { type: 'string', description: 'Kód volby ve skupině.', pattern: '^[a-zA-Z0-9_-]{1,50}$' },
                      name: { type: 'string', description: 'Název.', maxLength: 150 },
                      item_id: { type: 'integer', description: 'ID skladové karty.', minimum: 1 },
                      sku: { type: 'string', description: 'Jen v požadavku, místo `item_id`.', maxLength: 50 },
                      quantity: { type: 'string', description: 'Množství komponenty na jednu sadu.', pattern: '^\\d{1,11}(\\.\\d{1,3})?$' },
                      surcharges: {
                        type: 'object',
                        description: 'Příplatek za volbu podle měny (klíč = kód měny ISO 4217), částka bez DPH.',
                        additionalProperties: { type: 'string', description: 'Výše příplatku bez DPH v měně zadané klíčem.', pattern: '^\\d{1,12}(\\.\\d{1,2})?$' },
                      },
                    },
                    additionalProperties: false,
                    required: ['code', 'name', 'quantity'],
                  },
                },
              },
              additionalProperties: false,
              required: ['code', 'name', 'options'],
            },
          },
          prices: {
            type: 'object',
            description: 'Cenotvorba sady podle měny (klíč = kód měny ISO 4217). Měna bez záznamu = `sum`.',
            additionalProperties: {
              type: 'object',
              description: 'Nastavení výpočtu ceny sady v jedné měně.',
              properties: {
                mode: {
                  type: 'string',
                  description: '`sum` = součet cen komponent, `discount` = součet se slevou `discount_pct`, `fixed` = pevná cena `fixed_price` bez DPH.',
                  enum: ['sum', 'discount', 'fixed'],
                  default: 'sum',
                },
                discount_pct: {
                  type: ['string', 'null'],
                  description: 'Sleva v procentech (0–100), jen pro `discount`.',
                  pattern: '^\\d{1,3}(\\.\\d{1,3})?$',
                },
                fixed_price: {
                  type: ['string', 'null'],
                  description: 'Pevná cena bez DPH, nejvýš 6 desetinných míst, jen pro `fixed`.',
                  pattern: '^\\d{1,12}(\\.\\d{1,6})?$',
                },
              },
              additionalProperties: false,
            },
          },
        },
        additionalProperties: false,
      },
    },
    required: ['sku', 'name', 'definition'],
  }),
  endpoint('upsert_stock_sets_bulk', 'Hromadně založit nebo upravit sady podle SKU',
    'Hromadně založit nebo upravit sady podle SKU.',
    '/stock/sets/bulk', {
    method: 'POST',
    body: {
      sets: {
        type: 'array',
        description: 'Seznam sad k založení či aktualizaci podle SKU.',
        minItems: 1,
        maxItems: 200,
        items: {
          type: 'object',
          description: 'Jedna sada se skladovým kódem a úplnou definicí.',
          properties: {
            sku: {
              type: 'string',
              description: 'SKU sady. Pokud už taková karta existuje, nahradí její definici. Jinak založí novou sadu.',
              maxLength: 50,
            },
            name: {
              type: 'string',
              description: 'Povinné jen při zakládání nové karty; u existující karty se ignoruje.',
              maxLength: 255,
            },
            unit: { type: 'string', description: 'Kód měrné jednotky, například `ks`.', maxLength: 20 },
            item_type: { type: 'string', description: 'Druh skladové karty sady: obchodní zboží (`goods`) nebo vlastní výrobek (`product`).', enum: ['goods', 'product'] },
            vat_rate_id: { type: ['integer', 'null'], description: 'ID sazby DPH.', minimum: 1 },
            ean: { type: ['string', 'null'], description: 'Čárový kód EAN.', maxLength: 50 },
            note: { type: ['string', 'null'], description: 'Volitelná poznámka.' },
            is_active: { type: 'boolean', description: 'Zda je záznam aktivní a lze jej běžně používat.' },
            row_version: {
              type: 'integer',
              description: 'Volitelná optimistická kontrola. Bez ní se přepíše aktuální definice; s ní a jinou uloženou verzí vrátí položka `version_conflict`.',
              minimum: 0,
            },
            definition: {
              type: 'object',
              description: 'Složení sady. Musí obsahovat aspoň jednu komponentu nebo skupinu; nejvýše 100 komponent a 20 skupin. Komponenty musí být aktivní karty téže firmy. Komponentou smí být i jiná sada (nejvýše 12 úrovní), cyklus se odmítne (`set_cycle`).',
              properties: {
                components: {
                  type: 'array',
                  description: 'Pevné komponenty, které jsou součástí každé sady.',
                  maxItems: 100,
                  items: {
                    type: 'object',
                    description: 'Pevná komponenta sady. Kartu určuje buď `item_id`, nebo `sku` (jen v požadavku; odpověď vrací vždy `item_id`).',
                    properties: {
                      item_id: { type: 'integer', description: 'ID skladové karty.', minimum: 1 },
                      sku: {
                        type: 'string',
                        description: 'Jen v požadavku, místo `item_id`. Hledá se ve firmě požadavku.',
                        maxLength: 50,
                      },
                      quantity: {
                        type: 'string',
                        description: 'Kladné množství komponenty na jednu sadu (max 3 desetinná místa).',
                        pattern: '^\\d{1,11}(\\.\\d{1,3})?$',
                      },
                    },
                    additionalProperties: false,
                    required: ['quantity'],
                  },
                },
                groups: {
                  type: 'array',
                  description: 'Skupiny volitelných komponent, ze kterých zákazník vybírá.',
                  maxItems: 20,
                  items: {
                    type: 'object',
                    description: 'Volitelná skupina komponent (zákazník vybírá `min` až `max` voleb).',
                    properties: {
                      code: { type: 'string', description: 'Kód skupiny volitelných komponent.', pattern: '^[a-zA-Z0-9_-]{1,50}$' },
                      name: { type: 'string', description: 'Název.', maxLength: 150 },
                      min: { type: 'integer', description: 'Nejmenší počet voleb v této skupině.', minimum: 0, default: 0 },
                      max: { type: 'integer', description: 'Největší počet voleb v této skupině.', minimum: 1, default: 1 },
                      options: {
                        type: 'array',
                        description: 'Dostupné volby komponent v této skupině.',
                        maxItems: 50,
                        items: {
                          type: 'object',
                          description: 'Jedna volitelná komponenta sady.',
                          properties: {
                            code: { type: 'string', description: 'Kód volby ve skupině.', pattern: '^[a-zA-Z0-9_-]{1,50}$' },
                            name: { type: 'string', description: 'Název.', maxLength: 150 },
                            item_id: { type: 'integer', description: 'ID skladové karty.', minimum: 1 },
                            sku: { type: 'string', description: 'Jen v požadavku, místo `item_id`.', maxLength: 50 },
                            quantity: { type: 'string', description: 'Množství komponenty na jednu sadu.', pattern: '^\\d{1,11}(\\.\\d{1,3})?$' },
                            surcharges: {
                              type: 'object',
                              description: 'Příplatek za volbu podle měny (klíč = kód měny ISO 4217), částka bez DPH.',
                              additionalProperties: { type: 'string', description: 'Výše příplatku bez DPH v měně zadané klíčem.', pattern: '^\\d{1,12}(\\.\\d{1,2})?$' },
                            },
                          },
                          additionalProperties: false,
                          required: ['code', 'name', 'quantity'],
                        },
                      },
                    },
                    additionalProperties: false,
                    required: ['code', 'name', 'options'],
                  },
                },
                prices: {
                  type: 'object',
                  description: 'Cenotvorba sady podle měny (klíč = kód měny ISO 4217). Měna bez záznamu = `sum`.',
                  additionalProperties: {
                    type: 'object',
                    description: 'Nastavení výpočtu ceny sady v jedné měně.',
                    properties: {
                      mode: {
                        type: 'string',
                        description: '`sum` = součet cen komponent, `discount` = součet se slevou `discount_pct`, `fixed` = pevná cena `fixed_price` bez DPH.',
                        enum: ['sum', 'discount', 'fixed'],
                        default: 'sum',
                      },
                      discount_pct: {
                        type: ['string', 'null'],
                        description: 'Sleva v procentech (0–100), jen pro `discount`.',
                        pattern: '^\\d{1,3}(\\.\\d{1,3})?$',
                      },
                      fixed_price: {
                        type: ['string', 'null'],
                        description: 'Pevná cena bez DPH, nejvýš 6 desetinných míst, jen pro `fixed`.',
                        pattern: '^\\d{1,12}(\\.\\d{1,6})?$',
                      },
                    },
                    additionalProperties: false,
                  },
                },
              },
              additionalProperties: false,
            },
          },
          additionalProperties: false,
          required: ['sku', 'definition'],
        },
      },
    },
    required: ['sets'],
  }),
  endpoint('get_stock_set', 'Detail sady',
    'Detail sady.',
    '/stock/sets/{id}', {
    params: { id: { type: 'integer', description: 'ID karty sady.', minimum: 1 } },
  }),
  endpoint('replace_stock_set_definition', 'Úprava definice sady',
    'Úprava definice sady. Nahradí celou definici. `row_version` musí odpovídat uložené verzi, jinak 409 `version_conflict` (sadu mezitím změnil někdo jiný; načtěte ji znovu).',
    '/stock/sets/{id}', {
    method: 'PUT',
    confirm: true,
    preview: '/stock/sets/{id}',
    params: { id: { type: 'integer', description: 'ID karty sady.', minimum: 1 } },
    body: {
      row_version: { type: 'integer', description: 'Aktuální verze záznamu z jeho detailu. U změny musí odpovídat uložené verzi.', minimum: 0 },
      definition: {
        type: 'object',
        description: 'Složení sady. Musí obsahovat aspoň jednu komponentu nebo skupinu; nejvýše 100 komponent a 20 skupin. Komponenty musí být aktivní karty téže firmy. Komponentou smí být i jiná sada (nejvýše 12 úrovní), cyklus se odmítne (`set_cycle`).',
        properties: {
          components: {
            type: 'array',
            description: 'Pevné komponenty, které jsou součástí každé sady.',
            maxItems: 100,
            items: {
              type: 'object',
              description: 'Pevná komponenta sady. Kartu určuje buď `item_id`, nebo `sku` (jen v požadavku; odpověď vrací vždy `item_id`).',
              properties: {
                item_id: { type: 'integer', description: 'ID skladové karty.', minimum: 1 },
                sku: {
                  type: 'string',
                  description: 'Jen v požadavku, místo `item_id`. Hledá se ve firmě požadavku.',
                  maxLength: 50,
                },
                quantity: {
                  type: 'string',
                  description: 'Kladné množství komponenty na jednu sadu (max 3 desetinná místa).',
                  pattern: '^\\d{1,11}(\\.\\d{1,3})?$',
                },
              },
              additionalProperties: false,
              required: ['quantity'],
            },
          },
          groups: {
            type: 'array',
            description: 'Skupiny volitelných komponent, ze kterých zákazník vybírá.',
            maxItems: 20,
            items: {
              type: 'object',
              description: 'Volitelná skupina komponent (zákazník vybírá `min` až `max` voleb).',
              properties: {
                code: { type: 'string', description: 'Kód skupiny volitelných komponent.', pattern: '^[a-zA-Z0-9_-]{1,50}$' },
                name: { type: 'string', description: 'Název.', maxLength: 150 },
                min: { type: 'integer', description: 'Nejmenší počet voleb v této skupině.', minimum: 0, default: 0 },
                max: { type: 'integer', description: 'Největší počet voleb v této skupině.', minimum: 1, default: 1 },
                options: {
                  type: 'array',
                  description: 'Dostupné volby komponent v této skupině.',
                  maxItems: 50,
                  items: {
                    type: 'object',
                    description: 'Jedna volitelná komponenta sady.',
                    properties: {
                      code: { type: 'string', description: 'Kód volby ve skupině.', pattern: '^[a-zA-Z0-9_-]{1,50}$' },
                      name: { type: 'string', description: 'Název.', maxLength: 150 },
                      item_id: { type: 'integer', description: 'ID skladové karty.', minimum: 1 },
                      sku: { type: 'string', description: 'Jen v požadavku, místo `item_id`.', maxLength: 50 },
                      quantity: { type: 'string', description: 'Množství komponenty na jednu sadu.', pattern: '^\\d{1,11}(\\.\\d{1,3})?$' },
                      surcharges: {
                        type: 'object',
                        description: 'Příplatek za volbu podle měny (klíč = kód měny ISO 4217), částka bez DPH.',
                        additionalProperties: { type: 'string', description: 'Výše příplatku bez DPH v měně zadané klíčem.', pattern: '^\\d{1,12}(\\.\\d{1,2})?$' },
                      },
                    },
                    additionalProperties: false,
                    required: ['code', 'name', 'quantity'],
                  },
                },
              },
              additionalProperties: false,
              required: ['code', 'name', 'options'],
            },
          },
          prices: {
            type: 'object',
            description: 'Cenotvorba sady podle měny (klíč = kód měny ISO 4217). Měna bez záznamu = `sum`.',
            additionalProperties: {
              type: 'object',
              description: 'Nastavení výpočtu ceny sady v jedné měně.',
              properties: {
                mode: {
                  type: 'string',
                  description: '`sum` = součet cen komponent, `discount` = součet se slevou `discount_pct`, `fixed` = pevná cena `fixed_price` bez DPH.',
                  enum: ['sum', 'discount', 'fixed'],
                  default: 'sum',
                },
                discount_pct: {
                  type: ['string', 'null'],
                  description: 'Sleva v procentech (0–100), jen pro `discount`.',
                  pattern: '^\\d{1,3}(\\.\\d{1,3})?$',
                },
                fixed_price: {
                  type: ['string', 'null'],
                  description: 'Pevná cena bez DPH, nejvýš 6 desetinných míst, jen pro `fixed`.',
                  pattern: '^\\d{1,12}(\\.\\d{1,6})?$',
                },
              },
              additionalProperties: false,
            },
          },
        },
        additionalProperties: false,
      },
    },
    required: ['row_version', 'definition'],
  }),
  endpoint('download_stock_take_pdf', 'Inventurní soupis PDF',
    'Inventurní soupis PDF.',
    '/stock/takes/{id}/pdf', {
    file: true,
    params: { id: { type: 'integer', description: 'ID záznamu.', minimum: 1 } },
  }),
  endpoint('create_stock_vendor_offer', 'Nová nabídka dodavatele',
    'Nová nabídka dodavatele. Dvojice zboží × dodavatel je unikátní. druhý pokus vrátí `409 vendor_offer_exists`.',
    '/stock/vendor-offers', {
    method: 'POST',
    body: {
      stock_item_id: { type: 'integer', description: 'Skladová karta.', minimum: 1 },
      client_id: { type: 'integer', description: 'Karta klienta s příznakem „je dodavatel" (`is_vendor`).', minimum: 1 },
      vendor_sku: { type: ['string', 'null'], description: 'Kód zboží u dodavatele.', maxLength: 80 },
      purchase_price: { type: ['string', 'null'], description: 'Nákupní cena bez DPH' },
      currency_code: { type: 'string', description: 'Třípísmenný kód měny nákupní ceny, například CZK nebo EUR.', minLength: 3, maxLength: 3, default: 'CZK' },
      delivery_days: { type: ['integer', 'null'], description: 'Dodací lhůta od dodavatele ve dnech.', minimum: 0, maximum: 65535 },
      stock_qty: { type: ['string', 'null'], description: 'Množství' },
      stock_qty_updated_at: {
        type: ['string', 'null'],
        description: 'Kdy naposled množství přišlo. Doplní se samo při změně `stock_qty`. INFORMATIVNÍ. hlášená skladovost platí, dokud ji dodavatel nezmění; žádný práh stárnutí se neuplatňuje.',
      },
      availability_state: {
        type: 'string',
        description: 'Dostupnost u dodavatele: skladem (`in_stock`), na objednávku (`on_order`), nedostupná (`unavailable`) nebo neznámá (`unknown`).',
        enum: ['in_stock', 'on_order', 'unavailable', 'unknown'],
        default: 'unknown',
      },
      min_order_qty: { type: ['string', 'null'], description: 'Minimální objednací množství (kladné).' },
      package_qty: { type: ['string', 'null'], description: 'Velikost balení; objednávka se na ni zaokrouhluje nahoru.' },
      price_valid_to: { type: ['string', 'null'], description: 'Do kdy platí ceníková cena.', format: 'date' },
      data_source: {
        type: 'string',
        description: 'Odkud hodnoty přišly. ruční zápis, import ceníku, automatický kanál.',
        enum: ['manual', 'import', 'feed'],
        default: 'manual',
      },
      is_active: { type: 'boolean', description: 'Vyřazená nabídka zůstává kvůli historii', default: true },
      is_preferred: { type: 'boolean', description: 'Hlavní dodavatel karty; nejvýš jeden. ostatní se odznačí.' },
      note: { type: ['string', 'null'], description: 'Volitelná poznámka.', maxLength: 255 },
    },
    required: ['stock_item_id', 'client_id'],
  }),
];
