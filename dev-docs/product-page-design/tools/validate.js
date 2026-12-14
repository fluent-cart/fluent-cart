const {JSDOM} = require('jsdom');
const fs = require('fs');
const root = '/Volumes/Projects/wp';
const {VirtualConsole} = require('jsdom'); const vc = new VirtualConsole(); vc.on('jsdomError', e => { if (!/CSS/.test(e.message)) console.error('jsdomErr', e.message.slice(0,200)); }); const dom = new JSDOM('<!doctype html><html><body></body></html>', {runScripts: 'dangerously', pretendToBeVisual: true, virtualConsole: vc, url: 'https://wp.test/'});
const w = dom.window;
w.TextEncoder = require('util').TextEncoder; w.TextDecoder = require('util').TextDecoder; w.matchMedia = w.matchMedia || (() => ({matches: false, addListener() {}, removeListener() {}, addEventListener() {}, removeEventListener() {}}));
const deps = fs.readFileSync(__dirname + '/deps.txt', 'utf8').trim().split('\n').map(l => l.split('|')[1]).filter(s => s && !/jquery|utils\.min|admin\/js\/editor/.test(s));
deps.push('/wp-includes/js/dist/vendor/lodash.min.js');
for (const src of deps) {
  try { const sc = w.document.createElement('script'); sc.textContent = fs.readFileSync(root + src, 'utf8'); w.document.body.appendChild(sc); } catch (e) { console.error('load fail', src, e.message); }
}
w.FCATTRS = JSON.parse(fs.readFileSync(__dirname + '/fcattrs.json','utf8'));
const build = process.argv[3] === 'build';
const tree = build ? require(require('path').resolve(process.argv[4] || __dirname + '/example-page-tree.js')) : [];
// The copied schemas miss some editor attributes, and the serializer drops unregistered ones: register every attribute the tree sets.
const typeOf = v => Array.isArray(v) ? 'array' : v === null ? 'null' : typeof v;
w.TREEATTRS = {};
const collect = ([n, a = {}, c = []]) => { if (n.startsWith('fluent-cart/')) for (const [k, v] of Object.entries(a)) (w.TREEATTRS[n] = w.TREEATTRS[n] || {})[k] = {type: typeOf(v)}; c.forEach(collect); };
tree.forEach(collect);
w.eval(`
const {registerBlockType} = wp.blocks; const el = wp.element.createElement;
const IB = wp.blockEditor.InnerBlocks; const ubp = wp.blockEditor.useBlockProps;
wp.blockLibrary.registerCoreBlocks();
const nullSave = ['gallery-content','gallery-controls','variations','variation-price','quantity','buy-now-button','add-to-cart-button','product-title','excerpt','product-description','product-rating','stock','product-sku','price-range','bundle-items','product-package-description','sale-badge','sold-out-badge','write-a-review-button'];
const common = {title:'x', category:'widgets', attributes:{product_id:{type:['string','number']},query_type:{type:'string'},inside_product_info:{type:'string'},orientation:{type:'string'},thumb_size:{type:'string'},gap:{type:'string'},border_radius:{type:'string'},border_color:{type:'string'},active_border_color:{type:'string'},enableImageZoom:{type:'string'},bg_color:{type:'string'},border_width:{type:'string'},scrollableThumbs:{type:'string'},maxThumbnails:{type:'string'},label:{type:'string'},show_label:{type:'boolean'},columns:{type:'number'},posts_per_page:{type:'number'},template_version:{type:'number'},card_width:{type:'string'}}, supports:{html:false, color:{text:true,background:true}, typography:{fontSize:true,__experimentalFontWeight:true,__experimentalLetterSpacing:true,__experimentalTextTransform:true,lineHeight:true}, spacing:{margin:true,padding:true}}};
const A = n => ({...(TREEATTRS['fluent-cart/'+n]||{}), ...common.attributes, ...(FCATTRS['fluent-cart/'+n]||{}), ...(n==='product-info'?{variant_id:{type:'string'}}:{})});
nullSave.forEach(n => registerBlockType('fluent-cart/'+n, {...common, attributes: A(n), edit:()=>null, save:()=>null}));
['product-gallery','buy-section','product-reviews','product-review-summary-group'].forEach(n => registerBlockType('fluent-cart/'+n, {...common, attributes: A(n), edit:()=>null, save:()=>el(IB.Content)}));
registerBlockType('fluent-cart/product-card', {...common, attributes: A('product-card'), edit:()=>null, save:({attributes})=>attributes.template_version===1?el(IB.Content):null});
registerBlockType('fluent-cart/product-info', {...common, attributes: A('product-info'), supports:{html:false}, edit:()=>null, save:()=>{const p=ubp.save({className:'my-plugin-product-card'}); return el('div',p,el('div',{className:'product-card-inner'},el(IB.Content)));}});
registerBlockType('fluent-cart/related-product', {...common, attributes: A('related-product'), supports:{html:false}, edit:()=>null, save:()=>{const p=ubp.save({className:'fluent-cart-related-products'}); return el('div',p,el(IB.Content));}});
registerBlockType('fluent-cart/product-template', {...common, attributes: A('product-template'), supports:{html:false}, edit:()=>null, save:()=>{const p=ubp.save(); return el('div',{...p, className:'fluent-cart-related-product-template'},el(IB.Content));}});
`);
const content = fs.readFileSync(process.argv[2], 'utf8');
const blocks = w.wp.blocks.parse(content);
let bad = 0, total = 0; const counts = {};
const walk = (bs, path) => bs.forEach((b, i) => { const p = path + '[' + i + ']'; total++; counts[b.name] = (counts[b.name] || 0) + 1;
  const [ok, issues] = w.wp.blocks.validateBlock(b);
  if (!ok || b.name === 'core/missing') { bad++; console.log('INVALID', b.name, 'path', p);
    issues.forEach(is => { const a = is.args || []; console.log('   ', is.log ? '' : '', String(a[0]).replace(/%[so]/g, () => { const v = a.splice(1, 1)[0]; return typeof v === 'object' ? '' : v; }).slice(0, 600)); }); }
  walk(b.innerBlocks, p + '.'); });
walk(blocks, '');
console.log('fluent-cart blocks:', Object.entries(counts).filter(([k]) => k.startsWith('fluent-cart/')).map(([k, v]) => k.slice(12) + 'x' + v).join(' '));
console.log('blocks', total, 'invalid', bad);
if (build) {
  const mk = ([n, a = {}, c = []]) => w.wp.blocks.createBlock(n, a, c.map(mk));
  const out = w.wp.blocks.serialize(tree.map(mk));
  fs.writeFileSync((process.argv[5] || '/tmp/page.html'), out);
  console.log('built', out.length);
  // Self-check: every attribute the tree sets must survive serialize + parse.
  let dropped = 0;
  const same = (t, b) => { const [n, a = {}, c = []] = t;
    if (n.startsWith('fluent-cart/')) for (const [k, v] of Object.entries(a)) if (JSON.stringify(b.attributes[k]) !== JSON.stringify(v)) { dropped++; console.log('DROPPED', n, k); }
    c.forEach((child, i) => same(child, b.innerBlocks[i])); };
  const parsed = w.wp.blocks.parse(out).filter(b => b.name);
  tree.forEach((t, i) => same(t, parsed[i]));
  console.log('dropped attributes', dropped);
  if (dropped) process.exitCode = 1;
}
