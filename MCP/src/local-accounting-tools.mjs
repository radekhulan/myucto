import { randomUUID } from 'node:crypto';
import { isDeepStrictEqual } from 'node:util';
import { ApiError } from './client.mjs';
import { CONFIRM, seg } from './tool-shared.mjs';
import { bool, date, id, num, pick, schema, str } from './tool-schema.mjs';

const PREVIEW_TTL_MS = 10 * 60 * 1000;
const MAX_PENDING_PREVIEWS = 100;
const PREVIEW_ID = str('Identifikátor náhledu téhož požadavku. Při potvrzení ho převezmi z odpovědi nástroje.', {
  minLength: 36, maxLength: 36,
});
const ACCOUNT = str('Kód účtu z účtové osnovy firmy.', { minLength: 1, maxLength: 10 });
const DESCRIPTION = str('Popis účetního případu.', { maxLength: 255 });
const AMOUNT_CZK = num('Kladná částka v Kč s nejvýše dvěma desetinnými místy.', { exclusiveMinimum: 0 });
const JOURNAL_ANALYTICS = {
  cost_center: str('Středisko.', { maxLength: 50 }),
  dimensions: {
    type: 'object', description: 'Mapa ID typu dimenze na ID hodnoty.',
    additionalProperties: id('ID hodnoty dimenze.'),
  },
};

async function accountingCompany(client, tool) {
  const identity = await client.get('/auth/api-me', null, tool);
  const token = identity?.token;
  const supplier = identity?.supplier;
  const supplierId = Number(client.supplierId ?? token?.supplier_id);
  if (identity?.auth_method !== 'bearer' || token?.scope !== 'read_write' || token.system_write !== true
    || !Number.isSafeInteger(supplierId) || supplierId <= 0 || supplier?.id !== supplierId) {
    return null;
  }
  return supplier;
}

export async function listLocalAccountingTools(client, tools) {
  try {
    return tools.length > 0 && await accountingCompany(client, 'whoami') ? tools : [];
  } catch {
    return [];
  }
}

function cents(value, label, maxIntegerDigits = 13) {
  const match = /^(\d+)(?:\.(\d{1,2}))?$/.exec(String(value));
  if (!match || match[1].length > maxIntegerDigits) {
    throw new Error(`${label}: zadej kladnou částku s nejvýše dvěma desetinnými místy.`);
  }
  const positiveCents = BigInt(match[1]) * 100n + BigInt((match[2] ?? '').padEnd(2, '0'));
  if (positiveCents === 0n) throw new Error(`${label}: částka musí být kladná.`);
  return positiveCents;
}

function amountText(cents) {
  const digits = (cents < 0n ? -cents : cents).toString().padStart(3, '0');
  return `${cents < 0n ? '-' : ''}${digits.slice(0, -2)}.${digits.slice(-2)}`;
}

async function bankPostingPlan(client, a, tool) {
  const path = `/bank-transactions/${seg(a.id)}`;
  const [movement, posting] = await Promise.all([
    client.get(path, null, tool), client.get(`${path}/posting-preview`, null, tool),
  ]);
  const body = pick(a, ['debit_account_code', 'credit_account_code', 'description']);
  body.debit_account_code = body.debit_account_code.trim();
  body.credit_account_code = body.credit_account_code.trim();
  if (posting.reason) throw new Error(posting.message ?? `Zaúčtování zablokováno (${posting.reason}).`);
  if (movement.posting?.status === 'posted') throw new Error('Pohyb už je zaúčtovaný.');
  if (posting.matched || movement.match_status !== 'unmatched' || movement.resolution
    || movement.matched_other_items?.length || movement.posting?.transfer) {
    throw new Error('Tento nástroj je určen pro nezaúčtovaný pohyb bez vazby na úhradu nebo převod.');
  }
  const bankSide = movement.amount > 0 ? 'debit_account_code' : 'credit_account_code';
  if (!body.debit_account_code || !body.credit_account_code || body.debit_account_code === body.credit_account_code
    || !body[bankSide].startsWith('221')) {
    throw new Error('Zadej dva různé účty. U příjmu musí být bankovní účet 221 na MD, u výdaje na Dal.');
  }
  if (!Number.isFinite(movement.amount_czk) || movement.amount_czk === 0) {
    throw new Error('Korunová částka pohybu je nulová nebo ji server nemohl určit.');
  }
  return {
    method: 'post', path: `${path}/post`, body,
    preview: {
      movement, input: body, amount_czk: Math.abs(movement.amount_czk),
      bank_account_for_221: posting.bank_account_code, bank_account_resolved: posting.resolved,
      limitations: 'Veřejné API nemá náhled zadané kontace. Server při zápisu ověří účty a období a doplní číslování a analytiku.',
    },
  };
}

async function originalAmountPlan(client, a, tool) {
  const path = `/bank-transactions/${seg(a.id)}`;
  const amount = cents(a.amount, 'Původní částka', 11);
  const currency = a.currency.toUpperCase();
  const movement = await client.get(path, null, tool);
  if (!Object.hasOwn(movement, 'original_amount') || !Object.hasOwn(movement, 'original_currency')) {
    throw new Error('API neposkytlo současnou původní částku a měnu. Změnu proveďte v aplikaci.');
  }
  if (currency === movement.currency) throw new Error('Původní měna musí být odlišná od měny účtu.');
  const signed = movement.amount < 0 ? -amount : amount;
  const signedAmount = Number(amountText(signed));
  if (movement.original_currency === currency && Number(movement.original_amount) === signedAmount) {
    throw new Error('Pohyb už má zadanou původní částku i měnu.');
  }
  return {
    method: 'put', path: `${path}/original-amount`, body: { amount: amountText(amount), currency },
    preview: {
      movement,
      original_amount_before: movement.original_amount,
      original_currency_before: movement.original_currency,
      original_amount_after: signedAmount, original_currency_after: currency,
      limitations: 'U spárovaného pohybu může server přepočítat úhradu, vytvořit či přepsat zaúčtování. Výsledek přepočtu vrátí až zápis.',
    },
  };
}

async function journalPlan(client, a, tool) {
  if ((a.lines === undefined) === (a.pairs === undefined)) throw new Error('Zadej buď lines, nebo pairs.');
  const parsedDate = new Date(`${a.entry_date}T00:00:00Z`);
  if (a.entry_date.startsWith('0000-') || !Number.isFinite(parsedDate.getTime())
    || parsedDate.toISOString().slice(0, 10) !== a.entry_date) {
    throw new Error('Datum zápisu není platné.');
  }
  const body = pick(a, ['entry_date', 'description', 'document_no']);
  const totals = { debit: 0n, credit: 0n };
  if (a.lines) {
    body.lines = a.lines.map((line, index) => {
      const account_code = line.account_code.trim();
      if (!account_code) throw new Error(`Řádek ${index + 1}: zadej účet.`);
      const amount = cents(line.amount, `Řádek ${index + 1}`);
      totals[line.side] += line.is_red_storno ? -amount : amount;
      return { ...line, amount: Number(amountText(amount)), account_code };
    });
    if (totals.debit !== totals.credit) {
      throw new Error(`Zápis není vyrovnaný. MD ${amountText(totals.debit)} Kč, Dal ${amountText(totals.credit)} Kč.`);
    }
  } else {
    body.pairs = a.pairs.map((pair, index) => {
      const debit_account_code = pair.debit_account_code.trim();
      const credit_account_code = pair.credit_account_code.trim();
      if (!debit_account_code || !credit_account_code || debit_account_code === credit_account_code) {
        throw new Error(`Dvojice ${index + 1}: zadej dva různé účty.`);
      }
      const amount = cents(pair.amount, `Dvojice ${index + 1}`);
      totals.debit += pair.is_red_storno ? -amount : amount;
      return { ...pair, amount: Number(amountText(amount)), debit_account_code, credit_account_code };
    });
    totals.credit = totals.debit;
  }
  const form = await client.get('/accounting/entry-form', null, tool);
  const datedForm = form.history?.filter((row) => row.valid_from <= a.entry_date)
    .sort((left, right) => right.valid_from.localeCompare(left.valid_from))[0]?.entry_form ?? 'composite';
  return {
    method: 'post', path: '/accounting/journal', body,
    preview: {
      input: body, entry_form: datedForm,
      debit_total_czk: amountText(totals.debit), credit_total_czk: amountText(totals.credit),
      limitations: 'Náhled zobrazuje odesílané údaje a součty. Server až při zápisu ověří účty, dimenze a období a případně doplní číslo dokladu.',
    },
  };
}

export function createLocalAccountingTools() {
  const pending = new Map();

  function tool(name, title, description, properties, required, prepare, checkResult) {
    return {
      name, title, description, write: true,
      inputSchema: schema({ ...properties, confirm: CONFIRM, preview_id: PREVIEW_ID }, required),
      async run(client, args) {
        const now = Date.now();
        for (const [key, value] of pending) {
          if (value.expiresAt <= now) pending.delete(key);
        }
        if (args.confirm === true && !pending.has(args.preview_id)) {
          throw new Error('Tento náhled chybí, vypršel nebo už byl použit. Nejdřív si vyžádejte nový náhled.');
        }
        const supplier = await accountingCompany(client, name);
        if (!supplier) throw new Error('Nástroj vyžaduje již povolený plný zápis a jednoznačně zvolenou firmu.');
        const plan = await prepare(client, args, name);
        const snapshot = { name, supplier, plan };
        if (args.confirm !== true) {
          const previewId = randomUUID();
          if (pending.size >= MAX_PENDING_PREVIEWS) pending.delete(pending.keys().next().value);
          pending.set(previewId, { expiresAt: Date.now() + PREVIEW_TTL_MS, snapshot });
          return {
            confirmed: false, preview_id: previewId, expires_in_seconds: PREVIEW_TTL_MS / 1000,
            preview: { supplier, ...plan.preview },
          };
        }

        const approved = pending.get(args.preview_id);
        if (!approved || approved.expiresAt <= Date.now() || !isDeepStrictEqual(approved.snapshot, snapshot)) {
          throw new Error('Podklady nebo vstup se změnily, případně náhled vypršel. Vyžádejte a potvrďte nový náhled.');
        }
        for (const [key, value] of pending) {
          if (isDeepStrictEqual(value.snapshot, snapshot)) pending.delete(key);
        }
        try {
          const result = await client[plan.method](plan.path, plan.body, name);
          if (!checkResult(result, plan)) throw new Error('API nevrátilo očekávaný výsledek zápisu.');
          return { confirmed: true, supplier, result };
        } catch (error) {
          if (error instanceof ApiError && error.status >= 400 && error.status < 500) throw error;
          throw new Error(`Výsledek zápisu je nejistý: ${error.message} Před dalším pokusem ověřte v aplikaci, zda už proběhl.`);
        }
      },
    };
  }

  return [
    tool('post_bank_transaction', 'Ručně zaúčtovat bankovní pohyb',
      'Zaúčtuje jeden volný pohyb dvojicí MD/Dal. Ukaž uživateli firmu, pohyb, částku a kontaci z náhledu. '
      + 'Teprve po výslovném souhlasu pošli stejné údaje s preview_id a confirm: true.', {
        id: id('ID bankovního pohybu.'), debit_account_code: ACCOUNT, credit_account_code: ACCOUNT,
        description: DESCRIPTION,
      }, ['id', 'debit_account_code', 'credit_account_code'], bankPostingPlan,
      (result) => Number.isSafeInteger(result?.journal_entry_id) && result.journal_entry_id > 0),
    tool('set_bank_transaction_original_amount', 'Uložit původní částku bankovního pohybu',
      'Uloží doloženou původní částku v jiné měně účtu. Znaménko převezme z pohybu. Ukaž původní a novou hodnotu '
      + 'a možné zaúčtování při přepočtu úhrady. Teprve po výslovném souhlasu pošli stejné údaje s preview_id a confirm: true.', {
        id: id('ID bankovního pohybu.'),
        currency: str('Třípísmenný kód původní měny, např. EUR.', { minLength: 3, maxLength: 3, pattern: '^[A-Za-z]{3}$' }),
        amount: num('Kladná původní částka s nejvýše dvěma desetinnými místy.', { minimum: 0.01 }),
      }, ['id', 'currency', 'amount'], originalAmountPlan,
      (result, plan) => result?.original_amount === plan.preview.original_amount_after
        && result.original_currency === plan.preview.original_currency_after && Object.hasOwn(result, 'posting')),
    tool('create_journal_entry', 'Vytvořit ruční zápis v účetním deníku',
      'Zaúčtuje jeden ruční zápis. Zadej lines nebo pairs. Ukaž uživateli firmu, datum, údaje, účty a součty z náhledu. '
      + 'Teprve po výslovném souhlasu pošli stejné údaje s preview_id a confirm: true.', {
        entry_date: date('Datum účetního případu.'), description: DESCRIPTION,
        document_no: str('Číslo dokladu. Pokud chybí, může ho přidělit nastavení firmy.', { maxLength: 50 }),
        lines: {
          type: 'array', minItems: 2, description: 'Řádky složeného zápisu.',
          items: schema({
            account_code: ACCOUNT, side: str('debit = MD, credit = Dal.', { enum: ['debit', 'credit'] }),
            amount: AMOUNT_CZK, is_red_storno: bool('Snižuje obrat zadané strany.'), ...JOURNAL_ANALYTICS,
          }, ['account_code', 'side', 'amount']),
        },
        pairs: {
          type: 'array', minItems: 1, description: 'Dvojice účet MD / účet Dal.',
          items: schema({
            debit_account_code: ACCOUNT, credit_account_code: ACCOUNT, amount: AMOUNT_CZK,
            is_red_storno: bool('Snižuje obrat na obou stranách.'), ...JOURNAL_ANALYTICS,
            line_text: str('Text dvojice.', { maxLength: 255 }),
          }, ['debit_account_code', 'credit_account_code', 'amount']),
        },
      }, ['entry_date'], journalPlan, (result) => Number.isSafeInteger(result?.id) && result.id > 0),
  ];
}
