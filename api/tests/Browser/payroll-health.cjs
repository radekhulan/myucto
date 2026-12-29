const { chromium } = require('playwright-core')
const { readFileSync } = require('node:fs')
const assert = require('node:assert/strict')
const fixture = JSON.parse(readFileSync(0, 'utf8'))
const base = 'http://127.0.0.1:19867'
;(async () => {
    const browser = await chromium.launch({ channel: 'chrome' })
    const ctx = await browser.newContext({ viewport: { width: 1440, height: 1000 }, serviceWorkers: 'block' })
    const errors = []
    try {
        await ctx.route('**/*', route => new URL(route.request().url()).origin === base ? route.continue() : route.abort())
        await ctx.addCookies([{ name: 'hoz_test_session', value: fixture.session, url: base, httpOnly: true, sameSite: 'Lax' }])
        await ctx.addInitScript(id => localStorage.setItem('myinvoice.current_supplier_id', String(id)), fixture.supplier)
        const page = await ctx.newPage()
        page.on('pageerror', err => errors.push(err.message))
        page.on('response', async r => {
            if (r.status() >= 400 && !(r.status() === 422 && r.url().endsWith('/111/prepare'))) {
                errors.push(r.status() + ' ' + new URL(r.url()).pathname)
            }
        })
        await page.goto(base + '/payroll/submissions/health?period=2026-03&insurer=111&employment=' + fixture.employment + '&hoz=1')
        const content = page.frameLocator('iframe').first()
        const details = content.locator('[data-test="submissions-details-health"]')
        await details.waitFor()
        if (!await details.evaluate(node => node.open)) await details.locator(':scope > summary').click()
        const duty = content.locator('[data-test="health-hoz-duty"]:visible').first()
        await duty.waitFor({ timeout: 12000 })
        assert.equal(await content.locator('[data-test="health-notification-row"]:visible').count(), 1)
        assert.equal(await duty.isChecked(), true)
        const action = content.locator('[data-test="health-prepare-bulk-action"]')
        const expand = content.locator('details').filter({ has: action }).last()
        if (!await action.isVisible()) await expand.locator('summary').first().click()
        await action.click()
        const confirmation = content.locator('[data-test="health-prepare-bulk-confirm-address"]')
        await confirmation.waitFor()
        const error = await content.locator('[data-test="health-prepare-bulk-error"]').innerText()
        assert.match(error, /Jana Nováková/)
        if (process.env.PAYROLL_SCREENSHOTS) await page.screenshot({path:process.env.PAYROLL_SCREENSHOTS + '/HOZ-kontrola-adresy.png', fullPage:true})
        await confirmation.click()
        const result = content.locator('[data-test="health-prepare-bulk-result"]')
        await result.waitFor()
        assert.match(await result.innerText(), /prošlo kontrolou podle XSD/)
        const xmlDownload = page.waitForEvent('download')
        await content.locator('[data-test="health-prepare-bulk-download"]').click()
        const xml = await xmlDownload
        const bytes = readFileSync(await xml.path(), 'utf8')
        assert.match(bytes, /Pod lesem ev-15/)
        const changes = await page.evaluate(xml => {
            const doc = new DOMParser().parseFromString(xml, 'application/xml')
            const ns = 'http://vzp.cz/hromadneOznameniZamestnavatele/4'
            return {
                namespace: doc.documentElement.namespaceURI,
                count: doc.getElementsByTagNameNS(ns, 'zmenaZamestnance').length,
                codes: doc.getElementsByTagNameNS(ns, 'kodZmeny').length,
            }
        }, bytes)
        assert.deepEqual(changes, {namespace: 'http://vzp.cz/hromadneOznameniZamestnavatele/4', count: 1, codes: 1})
        assert.doesNotMatch(bytes, /Karel/)
        const pdfDownload = page.waitForEvent('download')
        await content.locator('[data-test="health-prepare-bulk-download-pdf"]').click()
        const pdf = await pdfDownload
        assert.equal(readFileSync(await pdf.path()).subarray(0, 5).toString(), '%PDF-')
        assert.deepEqual(errors, [])
        if (process.env.PAYROLL_SCREENSHOTS) await page.screenshot({path:process.env.PAYROLL_SCREENSHOTS + '/HOZ-pripraveno.png', fullPage:true})
        console.log('Headless Chromium selected one duty, confirmed the address, validated stored XML and downloaded that single duty.')
    } finally {
        await browser.close()
    }
})().catch(err => { console.error(err); process.exitCode = 1 })
