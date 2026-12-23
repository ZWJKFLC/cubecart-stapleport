const assert = require('node:assert/strict')
const path = require('node:path')
const {chromium} = require('playwright-core')

async function run() {
  const browser = await chromium.launch({executablePath:process.env.BROWSER_BIN, headless:true})
  try {
    const context = await browser.newContext()
    const page = await context.newPage()
    page.setDefaultTimeout(4000)
    const checkout = path.resolve(__dirname, '../modules/gateway/Stapleport/public/checkout.html')
    const invoice = {
      id:'test0001', amount:'1.00', address:'0x'+'2'.repeat(40), chainId:78756, symbol:'USDSP',
      token:'0x'+'0'.repeat(40), expiresAt:Date.now()+60000
    }
    let state='pending'
    const errors=[]
    page.on('pageerror',error=>errors.push(error))
    await page.context().addInitScript(()=>{
      window.copies=[]
      const account='0x'+'1'.repeat(40)
      window.sends=0
      window.mode='success'
      window.ethereum={async request({method}) {
        if (method==='eth_requestAccounts') return [account]
        if (method==='eth_accounts') {
          if (window.mode==='account' && ++window.accounts===2) return ['0x'+'3'.repeat(40)]
          return [account]
        }
        if (method==='eth_chainId') {
          if (window.mode==='chain' && ++window.chains===2) return '0x38'
          if (window.mode==='pause' && ++window.chains===2) await new Promise(resolve=>window.resume=resolve)
          return '0x133a4'
        }
        if (method!=='eth_sendTransaction') throw Error(method)
        window.sends++
        if (window.mode==='hash') throw {code:4001,transactionHash:'0x'+'b'.repeat(64)}
        if (window.mode==='reject') throw Object.assign(Error('Rejected'),{code:4001})
        if (window.mode==='timeout') throw Error('Unknown')
        return '0x'+'a'.repeat(64)
      }}
      Object.defineProperty(navigator,'clipboard',{value:{writeText:value=>window.copies.push(value)}})
    })
    await page.context().route('**/*',async route=>{
      const url=new URL(route.request().url())
      if (url.origin!=='https://shop.example') return route.abort()
      if (route.request().isNavigationRequest()) return route.fulfill({path:checkout,contentType:'text/html'})
      if (!url.searchParams.has('sp_status') || state==='error') return route.fulfill({status:409})
      await route.fulfill({json:{state,rate:'USD',invoice:{...invoice,address:state==='pending'?invoice.address:null}}})
    })
    const hidden=async()=>{
      assert.equal(await page.locator('#active').isVisible(),false)
      assert.equal(await page.locator('#address').textContent(),'')
      assert.equal(await page.locator('#scan').getAttribute('href'),null)
      assert.equal(await page.locator('#qr').getAttribute('src'),null)
    }
    await page.goto('https://shop.example/?sp_order=1&sp_checkout='+'f'.repeat(48))
    await page.locator('#copy').click()
    await page.locator('#active').waitFor()
    assert.deepEqual(await page.evaluate(()=>window.copies),[invoice.address])
    state='confirming'
    await page.locator('#copy').click()
    await page.waitForFunction(()=>document.querySelector('#state').textContent.includes('confirmation'))
    await hidden()
    assert.deepEqual(await page.evaluate(()=>window.copies),[invoice.address])
    state='test_paid'
    await page.reload()
    await page.locator('#done').waitFor()
    await hidden()
    state='pending'
    await page.reload()
    await page.locator('#active').waitFor()
    await page.evaluate(()=>window.dispatchEvent(new Event('pagehide')))
    await hidden()
    await page.reload()
    await page.locator('#active').waitFor()
    state='error'
    await page.locator('#copy').click()
    await page.waitForFunction(()=>document.querySelector('#state').textContent.includes('unavailable'))
    await hidden()
    assert.deepEqual(await page.evaluate(()=>window.copies),[])
    state='pending'
    await page.reload()
    const marker=()=>page.evaluate(()=>localStorage.getItem('collect:sent:test0001'))
    const attempt=async(p,mode)=>{
      await p.evaluate(mode=>{
        window.mode=mode
        window.chains=window.accounts=0
      },mode)
      await p.locator('#send').click()
    }
    await page.locator('#connect').click()
    for (const mode of ['chain','account','reject']) {
      await attempt(page,mode)
      await page.locator('#send').waitFor()
      assert.equal(await marker(),null)
      assert.equal(await page.evaluate(()=>window.sends),mode==='reject'?1:0)
    }
    state='test_paid'
    await attempt(page,'success')
    await page.locator('#done').waitFor()
    assert.equal(await page.evaluate(()=>window.sends),1)
    assert.equal(await marker(),null)
    state='pending'
    await page.reload()
    await page.locator('#connect').click()
    await attempt(page,'timeout')
    await page.waitForFunction(()=>window.sends===1)
    await hidden()
    assert.match(await marker(),/^waiting:/)
    await page.reload()
    await page.waitForFunction(()=>document.querySelector('#state').textContent.includes('Do not resend'))
    await hidden()
    invoice.id='test0002'
    await page.reload()
    await page.locator('#connect').click()
    const other=await page.context().newPage()
    other.setDefaultTimeout(5000)
    other.on('pageerror',error=>errors.push(error))
    await other.goto(page.url())
    await other.locator('#connect').click()
    await attempt(page,'pause')
    await page.waitForFunction(()=>typeof window.resume==='function')
    await attempt(other,'success')
    await other.locator('#active').waitFor()
    assert.equal(await other.evaluate(()=>window.sends),0)
    await page.evaluate(()=>window.resume())
    await page.locator('#receipt').waitFor()
    await other.waitForFunction(()=>document.querySelector('#state').textContent.includes('Do not resend'))
    await hidden()
    assert.equal(await other.locator('#active').isVisible(),false)
    assert.equal(await page.evaluate(()=>window.sends),1)
    await other.reload()
    await other.locator('#receipt').waitFor()
    assert.equal(await other.locator('#active').isVisible(),false)
    invoice.id='test0003'
    await page.reload()
    await page.locator('#connect').click()
    await attempt(page,'hash')
    await page.locator('#receipt').waitFor()
    await hidden()
    assert.equal(await page.evaluate(()=>localStorage.getItem('collect:sent:test0003')),'0x'+'b'.repeat(64))
    await page.addInitScript(()=>Object.defineProperty(navigator,'locks',{value:undefined}))
    invoice.id='test0004'
    await page.reload()
    await page.locator('#copy').waitFor()
    for (const selector of ['#connect','#auto','#send']) {
      assert.equal(await page.locator(selector).isVisible(),false)
    }
    assert.deepEqual(errors,[])
    console.log('Browser checkout tests passed')
  } finally {
    await browser.close()
  }
}
run().catch(error=>{console.error(error);process.exitCode=1})
