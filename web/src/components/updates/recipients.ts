/** Adresy oddělené čárkou, středníkem, mezerou nebo novým řádkem, bez opakování. */
export function splitRecipients(text: string): string[] {
  return [...new Set(text.split(/[\s,;]+/).map(x => x.trim().toLowerCase()).filter(Boolean))]
}
