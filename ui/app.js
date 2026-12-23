import translations from '../resources/lang/zh/checkout.json'
import QRCode from 'qrcode'
import {getAddress} from 'ethers'
import {assert,automatic,claim,explorer,isTest,request,send,validate,validHash} from './network.js'

const $ = id => document.getElementById(id)
const show = (id,visible=true) => { $(id).hidden = !visible }
const put = (id,text) => { $(id).textContent = text }
let zh = navigator.language.startsWith("zh")
const t = en => zh ? translations[en] : en
let a, account, busy=false, polling=false, submitted=false, state='loading', rate='', issue=''
const statusPath = '?sp_status='+new URLSearchParams(location.search).get('sp_checkout')
let expectedAddress, qrImage, refreshed=0, generation=0, reserved=false
const lock = ()=>'collect:sent:'+a.id
function link(el,hash) {
  if (!validHash(hash)) return
  $(el).href=explorer(a)+'/tx/'+hash
  show(el)
}
function remaining() {
  if (!a) return
  const s=Math.max(0,Math.ceil((a.expiresAt-Date.now())/1000))
  put('time',['pending','confirming','unavailable'].includes(state) ? [Math.floor(s/60),s%60].map(v=>String(v).padStart(2,'0')).join(':') : '')
  if (state==='pending' && (s<=15 || Date.now()-refreshed>=10000)) {
    state='unavailable'
    draw()
  }
}
function draw() {
  const test = !a || isTest(a)
  const active = !!a?.address && state==='pending' && !submitted && !busy && !document.hidden
  put('address',active?a.address:'')
  if (active) {
    if (!$('qr').hasAttribute('src')) $('qr').src=qrImage
    $('scan').href=explorer(a)+'/address/'+a.address
  } else {
    $('qr').removeAttribute('src')
    $('scan').removeAttribute('href')
  }
  document.documentElement.lang=zh?'zh':'en'
  put('language',zh?'English':'\u4e2d\u6587')
  put('network',!a?'Collect':test?'Stapleport Testnet · 78756':'BNB Smart Chain Mainnet · 56')
  put('title',t('Order total'))
  put('total',a?a.amount+' '+a.symbol:'…')
  put('rate',rate)
  put('note',!a?'':test?t('Only free test coins. No delivery or real purchase.'):t('Real payment. Send only USDT on BSC. Keep BNB for gas.'))
  const labels = {
    loading:t('Checking…'),pending:submitted?t('Sent or awaiting signature. Do not resend.'):t('Waiting for payment · checking automatically'),
    test_paid:t('Test payment confirmed'), paid:t('Payment confirmed'),
    review:t('Needs review. Do not pay again.'),confirming:t('Waiting for confirmation'),
    expired:t('Payment window closed'),unavailable:t('Verification unavailable. Do not pay.')
  }
  put('state',labels[state])
  show('active',active)
  show('auto',active && test && Number(a.amount)<100)
  put('auto',t('Pay with free coins · no wallet'))
  put('connect',account?account.slice(0,6)+'…'+account.slice(-4):t('Connect wallet'))
  show('send',Boolean(account))
  put('send',t('Switch & pay'))
  show('faucet',test && active)
  put('faucetLabel',t('Get free coins for a wallet'))
  put('claim',t('Request test USDSP'))
  put('funded',t('Faucet transaction ↗'))
  put('qrLabel',t('Or scan address · exact amount only'))
  put('copy',t('Copy'))
  put('scan',t('Explorer ↗'))
  put('receipt',t('View transaction ↗'))
  put('back',t('Return to shop'))
  put('warning',t('Stop if your wallet shows a security warning. Never share a recovery phrase.'))
  if (!navigator.locks) put('warning',$('warning').textContent+' '+t('Use only one checkout tab.'))
  const done=['paid','test_paid','review','expired'].includes(state)
  const paid=['paid','test_paid'].includes(state)
  show('done',done)
  put('badge',paid?'✓':'!')
  put('result',labels[state])
  put('detail',test?t('No fulfillment. Test coins have no monetary value.'):paid?t('The shop verifies settlement separately.'):t('Contact the shop before taking any further action.'))
  put('message',issue)
  for (const b of document.querySelectorAll('button:not(#language)')) b.disabled=busy || state==='loading'
  remaining()
}
async function check() {
  const ticket=generation
  assert(/^\?sp_status=[a-f0-9]{48}$/.test(statusPath))
  const data=await request(statusPath)
  const invoice=data.invoice
  assert(['pending','confirming','unavailable','test_paid','paid','expired','review'].includes(data.state))
  if (a) assert(JSON.stringify({...a,address:null})===JSON.stringify({...invoice,address:null}))
  if (data.state==='pending') {
    validate(invoice)
    assert(!expectedAddress || expectedAddress===invoice.address)
    if (!expectedAddress) {
      qrImage=await QRCode.toDataURL(invoice.address,{margin:4,width:296})
      expectedAddress=invoice.address
    }
  } else assert(invoice.address===null)
  assert(ticket===generation && !document.hidden)
  a=invoice
  const saved=localStorage.getItem(lock())
  submitted=!!saved
  link('receipt',saved)
  refreshed=Date.now()
  rate=data.rate.replace(/ · (\d{4}-\d{2}-\d{2})$/, '\n$1')
  if (['paid','test_paid','expired','review'].includes(data.state) && typeof data.back==='string'
      && data.back.startsWith('/') && !data.back.startsWith('//')) {
    const url=new URL(data.back,location.origin)
    if (url.origin===location.origin && !url.search && !url.hash && url.pathname===data.back) {
      $('back').href=url.href
      show('back')
    }
  }
  return data.state
}
async function poll() {
  if (polling || document.hidden || busy || ['paid','test_paid','expired','review'].includes(state)) return
  polling=check()
  try { state=await polling; if (state!=='pending') issue='' }
  catch {state='unavailable'}
  finally {polling=false; draw()}
}
async function preflight() {
  const ticket=generation
  if (polling) await polling
  assert(!submitted && !localStorage.getItem(lock()) && state==='pending')
  state='unavailable'
  state=await check()
  assert(ticket===generation && !document.hidden && state==='pending' && Date.now()+15000<a.expiresAt && !localStorage.getItem(lock()))
}
async function submit(name) {
  const ticket=generation
  const reserve=()=>{
    assert(ticket===generation && !document.hidden && !submitted && state==='pending')
    assert(Date.now()-refreshed<10000 && Date.now()+15000<a.expiresAt && !localStorage.getItem(lock()))
    localStorage.setItem(lock(),'waiting')
    submitted=reserved=true
  }
  const start=async()=>{
    assert(!localStorage.getItem(lock()))
    const tx=name==='auto'
      ?await automatic(a,async()=>{await preflight();reserve()})
      :await send(a,window.ethereum,account,preflight,reserve)
    localStorage.setItem(lock(),tx)
    link('receipt',tx)
  }
  if (navigator.locks) {
    await navigator.locks.request(lock(),{ifAvailable:true},held=>{assert(held);return start()})
  } else await start()
}
function action(id,fn) {
  $(id).onclick=async()=>{
    if (busy || document.hidden || !a?.address || state!=='pending' || submitted) return
    if (Date.now()+15000>=a.expiresAt && ['send','auto','copy'].includes(id)) {
      state='unavailable'
      draw()
      return
    }
    reserved=false
    busy=true
    issue=t('Working…')
    draw()
    try { await fn(); issue='' }
    catch(e) {
      if (e?.code===4001 && id==='send' && reserved && !e.hash && !e.transactionHash
          && !e.data?.hash && !e.data?.transactionHash && localStorage.getItem(lock())==='waiting') {
        localStorage.removeItem(lock())
        submitted=false
      }
      if (['send','auto'].includes(id) && !submitted && ['pending','unavailable'].includes(state)) {
        state='unavailable'
        try { state=await check() } catch {}
      }
      issue=submitted?t('Check the transaction before retrying.'):
        id==='connect'?t('Open in an EVM wallet browser and approve connection.'):
        t('Could not complete. Check wallet, address, network or faucet limits.')
    }
    finally {busy=false;draw()}
  }
}
$('language').onclick=()=>{zh=!zh;draw()}
action('connect',async()=>{
  account=getAddress((await window.ethereum.request({method:'eth_requestAccounts'}))[0])
  $('target').value=account
})
action('claim',async()=>link('funded',await claim(a,$('target').value.trim())))
action('copy',async()=>{
  await preflight()
  await navigator.clipboard.writeText(a.address)
  setTimeout(()=>put('copy',t('Copied')),0)
  setTimeout(draw,1800)
})
for (const name of ['auto','send']) action(name,()=>submit(name))
async function init(){
  const invalidate=()=>{
    generation++
    if (state==='pending') state='unavailable'
    draw()
  }
  window.addEventListener('storage',e=>{
    if (a && (e.key===null || e.key===lock())) {invalidate(); poll()}
  })
  window.addEventListener('pagehide',invalidate)
  window.addEventListener('pageshow',e=>{if (e.persisted) poll()})
  document.addEventListener('visibilitychange',()=>document.hidden?invalidate():poll())
  draw()
  await poll()
  setInterval(remaining,1000)
  setInterval(poll,5000)
}
if (window.top===window.self) init()
