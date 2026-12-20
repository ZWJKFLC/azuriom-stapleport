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
  if (!s && state==='pending') { state='expired'; draw() }
}
function draw() {
  const test = !a || isTest(a)
  const active = !!a && state==='pending' && !submitted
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
  show('faucet',test)
  put('faucetLabel',t('Get free coins for a wallet'))
  put('claim',t('Request test USDSP'))
  put('funded',t('Faucet transaction ↗'))
  put('qrLabel',t('Or scan address · exact amount only'))
  put('copy',t('Copy'))
  put('scan',t('Explorer ↗'))
  put('receipt',t('View transaction ↗'))
  put('back',t('Return to shop'))
  put('warning',t('Stop if your wallet shows a security warning. Never share a recovery phrase.'))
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
async function mount(invoice) {
  validate(invoice)
  const src=await QRCode.toDataURL(invoice.address,{margin:4,width:296})
  a=invoice
  $('qr').src=src
  put('address',a.address)
  $('scan').href=explorer(a)+'/address/'+a.address
  const saved=localStorage.getItem(lock())
  submitted=!!saved
  link('receipt',saved)
}
async function check() {
  assert(/^.sp_status=[a-f0-9]{48}$/.test(statusPath))
  const data=await request(statusPath)
  if (!a) await mount(data.invoice)
  rate=data.rate.replace(/ · (\d{4}-\d{2}-\d{2})$/, '\n$1')
  assert(JSON.stringify(a)===JSON.stringify(data.invoice))
  if (data.state==='paid' && data.back && !isTest(a)) {
    assert(data.back===statusPath.replace('/status/','/return/'))
    $('back').href=data.back
    show('back')
  }
  return data.state
}
async function poll() {
  if (polling || busy || ['paid','test_paid','expired','review'].includes(state)) return
  polling=true
  try { state=await check(); if (state!=='pending') issue='' }
  catch {state='unavailable'}
  finally {polling=false; draw()}
}
async function protect() {
  assert(!submitted && !localStorage.getItem(lock()))
  state=await check()
  assert(state==='pending' && Date.now()+15000<a.expiresAt && !localStorage.getItem(lock()))
  localStorage.setItem(lock(),'waiting')
  submitted=true
  draw()
}
function action(id,fn) {
  $(id).onclick=async()=>{
    if (busy) return
    busy=true
    issue=t('Working…')
    draw()
    try { await fn(); issue='' }
    catch(e) {
      if (e.code===4001 && id==='send' && submitted && localStorage.getItem(lock())==='waiting') {
        localStorage.removeItem(lock())
        submitted=false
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
  await navigator.clipboard.writeText(a.address)
  setTimeout(()=>put('copy',t('Copied')),0)
  setTimeout(draw,1800)
})
for (const name of ['auto','send']) action(name,async()=>{
  const tx=await (name==='auto'?automatic(a,protect):send(a,window.ethereum,account,protect))
  localStorage.setItem(lock(),tx)
  link('receipt',tx)
})
async function init(){
  draw()
  await poll()
  setInterval(remaining,1000)
  setInterval(poll,5000)
}
if (window.top===window.self) init()
