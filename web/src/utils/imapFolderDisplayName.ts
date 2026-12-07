const utf16be = new TextDecoder('utf-16be', { fatal: true, ignoreBOM: true })

export function imapFolderDisplayName(path: string): string {
  if (/[^\x20-\x7e]/.test(path)) return path

  return path.replace(/&([A-Za-z0-9+,]*)-/g, (original, encoded: string) => {
    if (!encoded) return '&'

    try {
      const binary = atob(encoded.replace(/,/g, '/'))
      const name = utf16be.decode(Uint8Array.from(binary, char => char.charCodeAt(0)))
      return /[\x20-\x7e]/.test(name) ? original : name
    } catch {
      return original
    }
  })
}
