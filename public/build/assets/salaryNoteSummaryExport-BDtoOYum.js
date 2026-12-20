import{u as P}from"./xlsx-C2K9OxTh.js";const $=[{value:"SolaimanLipi",label:"SolaimanLipi (Unicode)",fontFamily:"SolaimanLipi",isBijoy:!1},{value:"SutonnyMJ",label:"SutonnyMJ (Bijoy ANSI)",fontFamily:"SutonnyMJ",isBijoy:!0},{value:"Nikosh",label:"Nikosh (Unicode)",fontFamily:"Nikosh",isBijoy:!1},{value:"Kalpurush",label:"Kalpurush (Unicode)",fontFamily:"Kalpurush",isBijoy:!1}],Z=["","জানুয়ারি","ফেব্রুয়ারি","মার্চ","এপ্রিল","মে","জুন","জুলাই","আগস্ট","সেপ্টেম্বর","অক্টোবর","নভেম্বর","ডিসেম্বর"],E=["০","১","২","৩","৪","৫","৬","৭","৮","৯"];function U(e){return String(e??"").replace(/\d/g,n=>E[Number(n)])}function S(e){const n=Number(e||0),l=Number.isFinite(n)?Math.round(n*100)/100:0,o=l<0,a=Math.abs(l).toFixed(2),[r,c]=a.split(".");let m=r;if(r.length>3){const f=r.slice(-3);m=`${r.slice(0,-3).replace(/\B(?=(\d{2})+(?!\d))/g,",")},${f}`}return U(`${o?"-":""}${m}.${c}`)}const A=["শূন্য","এক","দুই","তিন","চার","পাঁচ","ছয়","সাত","আট","নয়","দশ","এগারো","বারো","তেরো","চৌদ্দ","পনেরো","ষোলো","সতেরো","আঠারো","উনিশ","বিশ","একুশ","বাইশ","তেইশ","চব্বিশ","পঁচিশ","ছাব্বিশ","সাতাশ","আটাশ","ঊনত্রিশ","ত্রিশ","একত্রিশ","বত্রিশ","তেত্রিশ","চৌত্রিশ","পঁয়ত্রিশ","ছত্রিশ","সাঁইত্রিশ","আটত্রিশ","ঊনচল্লিশ","চল্লিশ","একচল্লিশ","বিয়াল্লিশ","তেতাল্লিশ","চুয়াল্লিশ","পঁয়তাল্লিশ","ছেচল্লিশ","সাতচল্লিশ","আটচল্লিশ","ঊনপঞ্চাশ","পঞ্চাশ","একান্ন","বাহান্ন","তিপ্পান্ন","চুয়ান্ন","পঞ্চান্ন","ছাপ্পান্ন","সাতান্ন","আটান্ন","ঊনষাট","ষাট","একষট্টি","বাষট্টি","তেষট্টি","চৌষট্টি","পঁয়ষট্টি","ছেষট্টি","সাতষট্টি","আটষট্টি","ঊনসত্তর","সত্তর","একাত্তর","বাহাত্তর","তিয়াত্তর","চুয়াত্তর","পঁচাত্তর","ছিয়াত্তর","সাতাত্তর","আটাত্তর","ঊনআশি","আশি","একাশি","বিরাশি","তিরাশি","চুরাশি","পঁচাশি","ছিয়াশি","সাতাশি","আটাশি","ঊননব্বই","নব্বই","একানব্বই","বিরানব্বই","তিরানব্বই","চুরানব্বই","পঁচানব্বই","ছিয়ানব্বই","সাতানব্বই","আটানব্বই","নিরানব্বই"];function N(e){if(e===0)return A[0];const n=[],l=Math.floor(e/1e7),o=e%1e7,a=Math.floor(o/1e5),r=o%1e5,c=Math.floor(r/1e3),m=r%1e3,f=Math.floor(m/100),s=m%100;return l>0&&n.push(`${l>99?N(l):A[l]} কোটি`),a>0&&n.push(`${A[a]} লক্ষ`),c>0&&n.push(`${A[c]} হাজার`),f>0&&n.push(`${A[f]}শত`),s>0&&n.push(A[s]),n.join(" ")}function Q(e){const n=Number(e||0);if(!Number.isFinite(n))return"শূন্য টাকা মাত্র";const l=Math.round(Math.abs(n)*100),o=Math.floor(l/100),a=l%100;if(o===0&&a===0)return"শূন্য টাকা মাত্র";const r=[];return o>0&&r.push(`${N(o)} টাকা`),a>0&&r.push(`${A[a]} পয়সা`),`${n<0?"ঋণাত্মক ":""}${r.join(" ")} মাত্র`}function q(e){const n=String(e||"").trim();if(!n)return"সকল কর্মকর্তা ও কর্মচারীবৃন্দের";const l=n.toLowerCase();return l.includes("teacher")||l.includes("faculty")||n.includes("শিক্ষক")?"শিক্ষকবৃন্দের":(l.includes("officer")||n.includes("কর্মকর্তা"))&&!l.includes("staff")&&!l.includes("employee")?"কর্মকর্তাবৃন্দের":l.includes("11")&&l.includes("16")||n.includes("১১-১৬")||n.includes("১১–১৬")||l.includes("class 3")||l.includes("3rd class")||l.includes("third class")?"বেতন গ্রেড : ১১-১৬ এর জনবলের":l.includes("17")&&l.includes("20")||n.includes("১৭-২০")||n.includes("১৭–২০")||l.includes("class 4")||l.includes("4th class")||l.includes("fourth class")?"বেতন গ্রেড : ১৭-২০ এর জনবলের":"সকল কর্মকর্তা ও কর্মচারীবৃন্দের"}const C=[{key:"basic",order:1,labelBn:"মূল বেতন",test:e=>/^basic(\s+pay|\s+salary|\s+wage|\s+arrear)?$/.test(e)||e.includes("basic arrear")},{key:"hra",order:2,labelBn:"বাড়ী ভাড়া ভাতা",test:e=>/house\s*rent|\bhra\b/.test(e)},{key:"medical",order:3,labelBn:"চিকিৎসা ভাতা",test:e=>e.includes("medical")},{key:"special_benefit",order:4,labelBn:"বিশেষ সুবিধা",test:e=>e.includes("special benefit")},{key:"education",order:5,labelBn:"শিক্ষা সহায়ক ভাতা",test:e=>e.includes("education")},{key:"charge_allowance",order:6,labelBn:"দায়িত্ব ভাতা",test:e=>/charge\s*allowance|\bcharge\b/.test(e)},{key:"mobile",order:7,labelBn:"মোবাইল ভাতা",test:e=>e.includes("mobile")},{key:"telephone",order:8,labelBn:"টেলিফোন ভাতা",test:e=>/telephone|\btel\.?\b/.test(e)},{key:"tiffin",order:9,labelBn:"টিফিন ভাতা",test:e=>e.includes("tiffin")},{key:"travel",order:10,labelBn:"যাতায়াত ভাতা",test:e=>/travel|conveyance/.test(e)},{key:"washing",order:11,labelBn:"ধোলাই ভাতা",test:e=>/wash|dhobi/.test(e)},{key:"entertainment",order:12,labelBn:"আপ্যায়ন ভাতা",test:e=>/entertainment|sumptuary/.test(e)},{key:"domestic_aid",order:13,labelBn:"গৃহকর্মী সহায়তা ভাতা",test:e=>/domestic/.test(e)},{key:"dearness",order:14,labelBn:"মহার্ঘ ভাতা",test:e=>/dearness/.test(e)},{key:"festival",order:15,labelBn:"উৎসব ভাতা",test:e=>/festival|bonus/.test(e)}],_=[{key:"gpf",order:1,labelBn:"সাধারণ ভবিষ্য তহবিল (জিপিএফ)",test:e=>/\bgpf\b|provident\s*fund/.test(e)},{key:"income_tax",order:2,labelBn:"আয়কর",test:e=>/income\s*tax|\btax\b/.test(e)},{key:"house_rent_deduction",order:3,labelBn:"বাড়ী ভাড়া কর্তন",test:e=>/house\s*rent|\bhra\b/.test(e)},{key:"vehicle_deduction",order:4,labelBn:"যানবাহন / গাড়ী বাবদ কর্তন",test:e=>/vehicle|transport/.test(e)},{key:"utility_deduction",order:5,labelBn:"বিদ্যুৎ / পানি / গ্যাস বিল",test:e=>/electric|water|gas|utility/.test(e)},{key:"benevolent",order:6,labelBn:"কল্যাণ তহবিল",test:e=>/benevolent|welfare/.test(e)},{key:"group_insurance",order:7,labelBn:"যৌথ বীমা",test:e=>/insurance/.test(e)},{key:"loan_recovery",order:8,labelBn:"ঋণ কর্তন",test:e=>/loan|advance/.test(e)},{key:"special_benefit_recovery",order:9,labelBn:"বিশেষ সুবিধা সমন্বয় / কর্তন",test:e=>e.includes("special benefit")},{key:"basic_increment_adjustment",order:10,labelBn:"বেতন ইনক্রিমেন্ট সমন্বয়",test:e=>e.includes("increment")},{key:"revenue_stamp",order:90,labelBn:"রাজস্ব স্ট্যাম্প",test:e=>/revenue\s*stamp|\bstamp\b/.test(e)}];function X(e){return String(e||"").replace(/\s*\(arrear\)\s*/gi," ").replace(/\s+arrear$/gi,"").trim()}function O(e,n){const l=X(e),o=l.toLowerCase();for(const r of n)if(r.test(o))return{key:r.key,label:r.labelBn,order:r.order};const a=l||String(e||"").trim()||"অন্যান্য";return{key:`custom:${a.toLowerCase()}`,label:a,order:50}}function I(e){const n=Number(e);return Number.isFinite(n)?Math.round(n*100):0}function ee(e=[]){const n=new Map,l=new Map,o=(s,u,h,y)=>{if(h===0)return;const g=O(u,y),T=s.get(g.key);T?T.cents+=h:s.set(g.key,{key:g.key,label:g.label,order:g.order,cents:h,comment:""})};for(const s of e||[]){const u=Array.isArray(s.allowances)?s.allowances:[],h=Array.isArray(s.deductions)?s.deductions:[];let y=0;for(const i of u){const p=i.total??Number(i.current||0)+Number(i.arrear||0),w=I(p);y+=w,o(n,i.title||i.name||"অন্যান্য ভাতা",w,C)}let g=0;for(const i of h){const p=i.total??Number(i.current||0)+Number(i.arrear||0),w=I(p);g+=w,o(l,i.title||i.name||"অন্যান্য কর্তন",w,_)}if(String(s.source||"").includes("CALCULATOR_SNAPSHOT")&&Array.isArray(s.arrear_rows))for(const i of s.arrear_rows){const p=i.final_amount??i.amount??i.total??0,w=I(p);if(w!==0){if(i.direction==="payable"){const t=i.code==="BASIC_ARREAR_GROSS"?"Basic Pay":i.title||"অন্যান্য ভাতা";y+=w,o(n,t,w,C)}else if(i.direction==="deduction"){let t=i.title||"অন্যান্য কর্তন";i.code==="ADDITIONAL_GPF"?t="GPF":i.code==="HOUSE_RENT_RECOVERY"?t="House Rent Deduction":i.code==="SPECIAL_BENEFIT_RECOVERY"?t="Special Benefit Recovery":i.code==="BASIC_INCREMENT_ADJUSTMENT"&&(t="Basic Increment Adjustment"),g+=w,o(l,t,w,_)}}}u.length===0&&I(s.gross)!==0&&y===0&&o(n,"Basic Pay",I(s.gross),C),h.length===0&&I(s.total_deductions)!==0&&g===0&&o(l,"অন্যান্য কর্তন",I(s.total_deductions),_)}const a=Array.from(n.values()).filter(s=>s.cents!==0).sort((s,u)=>s.order-u.order||u.cents-s.cents).map((s,u)=>({sl:u+1,key:s.key,label:s.label,amount:s.cents/100,cents:s.cents,comment:""})),r=Array.from(l.values()).filter(s=>s.cents!==0).sort((s,u)=>s.order-u.order||u.cents-s.cents).map((s,u)=>({sl:u+1,key:s.key,label:s.label,amount:s.cents/100,cents:s.cents,comment:""})),c=a.reduce((s,u)=>s+u.cents,0),m=r.reduce((s,u)=>s+u.cents,0),f=c-m;return{employeeCount:(e||[]).length,allowanceRows:a,deductionRows:r,grossTotal:c/100,deductionTotal:m/100,netPayable:f/100}}new Set("কখগঘঙচছজঝঞটঠডঢণতথদধনপফবভমযরলশষসহড়ঢ়য়".split(""));const z={ক্ষ্ম:"²",ক্ষ:"ÿ",জ্ঞ:"Á",ঞ্জ:"Ä",ঞ্চ:"Â",ঙ্ক:"¼",ঙ্গ:"½",ক্ত:"³",ক্র:"µ",ক্ল:"K¬",ক্ক:"°",ক্ট:"±",ক্স:"·",ক্ব:"K¡",ক্ম:"K¥",গ্র:"MÖ",গ্ল:"Mø",গ্ধ:"»",গ্ন:"Mœ",গ্ব:"M¡",গ্ম:"M¥",ঘ্ন:"Nœ",ঘ্র:"Nª",চ্চ:"”P",চ্ছ:"”Q",চ্ছ্ব:"”Q¡",জ্জ:"¾",জ্জ্ব:"¾¡",জ্ঝ:"À",জ্ব:"R¡",জ্র:"Rª",ট্ট:"Æ",ট্ব:"U¡",ট্ম:"U¥",ট্র:"Uª",ড্ড:"Ç",ড্র:"Wª",ণ্ট:"È",ণ্ঠ:"É",ণ্ড:"Ê",ণ্ঢ:"Ë",ণ্ণ:"Yœ",ণ্ব:"Y¡",ণ্ম:"Y¥",ত্ত:"Ë",ত্ত্ব:"Ë¡",ত্থ:"Ì",ত্ন:"Zœ",ত্ম:"Z¥",ত্ব:"Z¡",ত্র:"Î",থ্ব:"_¡",থ্র:"_ª",দ্দ:"Ï",দ্ধ:"×",দ্ব:"Ø",দ্ম:"Ù",দ্র:"Ð",দ্ভ:"™¢",ধ্ন:"aœ",ধ্ব:"a¡",ধ্ম:"a¥",ধ্র:"aª",ন্ট:"›U",ন্ঠ:"›V",ন্ড:"Û",ন্ত:"šÍ",ন্ত্ব:"šÍ¡",ন্ত্র:"š¿",ন্থ:"š’",ন্দ:"›`",ন্দ্ব:"›`¡",ন্দ্র:"›`ª",ন্ধ:"Ü",ন্ধ্র:"Üª",ন্ন:"bœ",ন্ব:"b¡",ন্ম:"b¥",ন্স:"Ý",প্ট:"Þ",প্ত:"ß",প্ন:"cœ",প্প:"à",প্ল:"cø",প্র:"cÖ",প্স:"á",ফ্ল:"d¬",ফ্র:"d«",ব্জ:"â",ব্দ:"ã",ব্ধ:"ä",ব্ব:"eŸ",ব্ল:"eø",ব্র:"eª",ভ্ল:"f¬",ভ্র:"å",ম্ন:"gœ",ম্প:"¤ú",ম্প্র:"¤úÖ",ম্ফ:"¤¢",ম্ব:"¤^",ম্ভ:"¤¢",ম্ভ্র:"¤¢ª",ম্ম:"¤§",ম্ল:"¤ø",ম্র:"gª",ল্ক:"é",ল্গ:"ê",ল্ট:"ë",ল্ড:"ì",ল্প:"í",ল্ফ:"î",ল্ব:"j¡",ল্ম:"j¥",ল্ল:"jø",শ্চ:"ð",শ্ছ:"ñ",শ্ন:"kœ",শ্ব:"k¡",শ্ম:"k¥",শ্ল:"kø",শ্র:"kÖ",ষ্ক:"®‹",ষ্ট:"ó",ষ্ঠ:"ô",ষ্ণ:"ò",ষ্প:"®ú",ষ্ফ:"®¢",ষ্ম:"®§",স্ক:"¯‹",স্খ:"ö",স্ট:"÷",স্ত:"¯Í",স্ত্র:"¯¿",স্থ:"¯’",স্ন:"mœ",স্প:"¯ú",স্ফ:"ù",স্ব:"¯^",স্ম:"¯§",স্ল:"¯ø",স্র:"mª",হ্ণ:"nè",হ্ন:"ý",হ্ব:"n¡",হ্ম:"þ",হ্ল:"n¬",হ্র:"nª",রু:"iæ",রূ:"iƒ",গু:"¸",শু:"ï",হু:"û",হৃ:"ü",ন্তু:"š‘",স্তু:"¯‘",ত্রু:"Îæ",দ্রু:"Ðæ"},R={অ:"A",আ:"Av",ই:"B",ঈ:"C",উ:"D",ঊ:"E",ঋ:"F",এ:"G",ঐ:"H",ও:"I",ঔ:"J",ক:"K",খ:"L",গ:"M",ঘ:"N",ঙ:"O",চ:"P",ছ:"Q",জ:"R",ঝ:"S",ঞ:"T",ট:"U",ঠ:"V",ড:"W",ঢ:"X",ণ:"Y",ত:"Z",থ:"_",দ:"`",ধ:"a",ন:"b",প:"c",ফ:"d",ব:"e",ভ:"f",ম:"g",য:"h",র:"i",ল:"j",শ:"k",ষ:"l",স:"m",হ:"n",ড়:"o",ঢ়:"p",য়:"q","ৎ":"r","ং":"s","ঃ":"t","ঁ":"u","া":"v","ি":"w","ী":"x","ু":"y","ূ":"~","ৃ":"…","ে":"‡","ৈ":"ˆ","ৗ":"Š","্":"&","০":"0","১":"1","২":"2","৩":"3","৪":"4","৫":"5","৬":"6","৭":"7","৮":"8","৯":"9","।":"|","৳":"$","–":"-","—":"-"},W=Object.keys(z).sort((e,n)=>n.length-e.length);function G(e){if(!e)return"";let n=String(e).replace(/ব\u09BC/g,"র").replace(/ড\u09BC/g,"ড়").replace(/ঢ\u09BC/g,"ঢ়").replace(/য\u09BC/g,"য়").replace(/ো/g,"ো").replace(/ৌ/g,"ৌ");n=n.replace(/র্([ক-হড়-য়](?:্[ক-হড়-য়])*)/g,"$1"),n=n.replace(/([ক-হড়-য়](?:্[ক-হড়-য়])*)(?:\uE001)?([িেৈ])/g,(a,r,c)=>{const m=a.includes("");return c+r+(m?"":"")});let l="",o=0;for(;o<n.length;){const a=n[o];if(a===""){l+="©",o+=1;continue}if(a==="্"&&n[o+1]==="য"){l+="¨",o+=2;continue}if(a==="্"&&n[o+1]==="র"){l+="ª",o+=2;continue}let r=!1;for(const c of W)if(n.startsWith(c,o)){l+=z[c],o+=c.length,r=!0;break}r||(Object.prototype.hasOwnProperty.call(R,a)?l+=R[a]:l+=a,o+=1)}return l}function D(e,n){return $.find(o=>o.value===n)?.isBijoy?G(e):String(e??"")}const H=(()=>{const e=new Uint32Array(256);for(let n=0;n<256;n++){let l=n;for(let o=0;o<8;o++)l=l&1?3988292384^l>>>1:l>>>1;e[n]=l>>>0}return e})();function V(e){let n=4294967295;for(let l=0;l<e.length;l++)n=H[(n^e[l])&255]^n>>>8;return(n^4294967295)>>>0}function j(e){const n=new TextEncoder,l=[],o=[];let a=0;for(const h of e){const y=n.encode(h.name),g=typeof h.content=="string"?n.encode(h.content):h.content,T=V(g),i=new Uint8Array(30+y.length),p=new DataView(i.buffer);p.setUint32(0,67324752,!0),p.setUint16(4,20,!0),p.setUint16(6,2048,!0),p.setUint16(8,0,!0),p.setUint16(10,0,!0),p.setUint16(12,21537,!0),p.setUint32(14,T,!0),p.setUint32(18,g.length,!0),p.setUint32(22,g.length,!0),p.setUint16(26,y.length,!0),p.setUint16(28,0,!0),i.set(y,30),l.push(i,g);const w=new Uint8Array(46+y.length),t=new DataView(w.buffer);t.setUint32(0,33639248,!0),t.setUint16(4,20,!0),t.setUint16(6,20,!0),t.setUint16(8,2048,!0),t.setUint16(10,0,!0),t.setUint16(12,0,!0),t.setUint16(14,21537,!0),t.setUint32(16,T,!0),t.setUint32(20,g.length,!0),t.setUint32(24,g.length,!0),t.setUint16(28,y.length,!0),t.setUint16(30,0,!0),t.setUint16(32,0,!0),t.setUint16(34,0,!0),t.setUint16(36,0,!0),t.setUint32(38,0,!0),t.setUint32(42,a,!0),w.set(y,46),o.push(w),a+=i.length+g.length}const r=o.reduce((h,y)=>h+y.length,0),c=new Uint8Array(22),m=new DataView(c.buffer);m.setUint32(0,101010256,!0),m.setUint16(4,0,!0),m.setUint16(6,0,!0),m.setUint16(8,e.length,!0),m.setUint16(10,e.length,!0),m.setUint32(12,r,!0),m.setUint32(16,a,!0),m.setUint16(20,0,!0);const f=a+r+c.length,s=new Uint8Array(f);let u=0;for(const h of l)s.set(h,u),u+=h.length;for(const h of o)s.set(h,u),u+=h.length;return s.set(c,u),s}function F(e){return String(e??"").replace(/&/g,"&amp;").replace(/</g,"&lt;").replace(/>/g,"&gt;").replace(/"/g,"&quot;").replace(/'/g,"&apos;")}function M(e,n,l){const o=new Blob([e],{type:n}),a=URL.createObjectURL(o),r=document.createElement("a");r.href=a,r.download=l,document.body.appendChild(r),r.click(),document.body.removeChild(r),setTimeout(()=>URL.revokeObjectURL(a),1500)}function J(e){const n=$.find(t=>t.value===e.font)||$[0],l=n.fontFamily,o=t=>D(t,n.value),a=[],r=(t,d=82,x=18)=>{const k=String(t||"");if(!k.trim())return 14;const b=k.split(`
`).reduce((v,B)=>v+Math.max(1,Math.ceil(B.length/d)),0);return Math.max(22,b*x+6)},c=(t,d,x)=>{const k=o(t);a.push({cells:[{col:0,value:k,style:d}],merge:[0,3],height:x??r(t)})},m=(t=12)=>{a.push({cells:[],height:t})};String(e.subject1||"").trim()&&c(e.subject1.trim(),1,r(e.subject1,75,20)),String(e.introLine||"").trim()&&(m(8),c(e.introLine.trim(),2,r(e.introLine,82,18))),m(8),a.push({cells:[{col:0,value:o("ক্রমিক"),style:3},{col:1,value:o("খাতভিত্তিক বেতন-ভাতাদির বিবরণ"),style:3},{col:2,value:o("টাকার পরিমাণ"),style:3},{col:3,value:o("মন্তব্য"),style:3}],height:24}),(e.allowanceRows||[]).forEach((t,d)=>{a.push({cells:[{col:0,value:o(U(d+1)),style:4},{col:1,value:o(t.label),style:5},{col:2,value:o(S(t.amount)),style:6},{col:3,value:o(t.comment||""),style:5}],height:21})}),a.push({cells:[{col:0,value:"",style:9},{col:1,value:o("মোট বেতন-ভাতাদি"),style:7},{col:2,value:o(S(e.grossTotal)),style:8},{col:3,value:"",style:9}],height:23}),m(12),a.push({cells:[{col:0,value:o("ক্রমিক"),style:3},{col:1,value:o("বিভিন্ন তহবিলে কর্তনাদির বিবরণ"),style:3},{col:2,value:o("টাকার পরিমাণ"),style:3},{col:3,value:o("মন্তব্য"),style:3}],height:24}),(e.deductionRows||[]).forEach((t,d)=>{a.push({cells:[{col:0,value:o(U(d+1)),style:4},{col:1,value:o(t.label),style:5},{col:2,value:o(S(t.amount)),style:6},{col:3,value:o(t.comment||""),style:5}],height:21})}),a.push({cells:[{col:0,value:"",style:9},{col:1,value:o("সর্বমোট কর্তনাদি"),style:7},{col:2,value:o(S(e.deductionTotal)),style:8},{col:3,value:"",style:9}],height:23}),a.push({cells:[{col:0,value:"",style:9},{col:1,value:o("নীট পরিশোধযোগ্য"),style:7},{col:2,value:o(S(e.netPayable)),style:8},{col:3,value:"",style:9}],height:24}),m(10),String(e.netPayableLine||"").trim()&&c(e.netPayableLine.trim(),10,r(e.netPayableLine,80,19)),String(e.postTableParagraph||"").trim()&&(m(10),c(e.postTableParagraph.trim(),2,r(e.postTableParagraph,82,18))),String(e.bankAdviceSubject||"").trim()&&(m(14),c(e.bankAdviceSubject.trim(),1,r(e.bankAdviceSubject,78,19))),String(e.bankAdviceParagraph||"").trim()&&(m(8),c(e.bankAdviceParagraph.trim(),2,r(e.bankAdviceParagraph,82,18)));for(const t of e.extraParagraphs||[]){const d=String(t?.text??t??"").trim();d&&(m(10),c(d,2,r(d,82,18)))}const f=(e.signatures||[]).map(t=>String(t||"").trim()).filter(Boolean);if(f.length>0){m(28);for(let t=0;t<f.length;t+=2){const d=f[t],x=f[t+1];x?a.push({cells:[{col:0,value:o(d),style:11},{col:2,value:o(x),style:11}],customMerges:[[0,1],[2,3]],height:24}):a.push({cells:[{col:0,value:o(d),style:11}],merge:[0,3],height:24}),t+2<f.length&&m(26)}}const s=[],u=a.map((t,d)=>{const x=d+1;if(t.merge){const[v,B]=t.merge;s.push(`${P.encode_cell({r:d,c:v})}:${P.encode_cell({r:d,c:B})}`)}if(t.customMerges)for(const[v,B]of t.customMerges)s.push(`${P.encode_cell({r:d,c:v})}:${P.encode_cell({r:d,c:B})}`);const k=(t.cells||[]).map(v=>`<c r="${P.encode_cell({r:d,c:v.col})}" t="inlineStr" s="${v.style}"><is><t xml:space="preserve">${F(v.value)}</t></is></c>`).join(""),b=t.height?` ht="${t.height}" customHeight="1"`:"";return`<row r="${x}"${b}>${k}</row>`}).join(""),h=s.length?`<mergeCells count="${s.length}">${s.map(t=>`<mergeCell ref="${t}"/>`).join("")}</mergeCells>`:"",y=`<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <fonts count="3">
    <font><sz val="12"/><name val="${F(l)}"/></font>
    <font><b/><sz val="12"/><name val="${F(l)}"/></font>
    <font><b/><sz val="13"/><name val="${F(l)}"/></font>
  </fonts>
  <fills count="3">
    <fill><patternFill patternType="none"/></fill>
    <fill><patternFill patternType="gray125"/></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFF1F5F9"/><bgColor indexed="64"/></patternFill></fill>
  </fills>
  <borders count="2">
    <border><left/><right/><top/><bottom/><diagonal/></border>
    <border>
      <left style="thin"><color rgb="FF334155"/></left>
      <right style="thin"><color rgb="FF334155"/></right>
      <top style="thin"><color rgb="FF334155"/></top>
      <bottom style="thin"><color rgb="FF334155"/></bottom>
      <diagonal/>
    </border>
  </borders>
  <cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>
  <cellXfs count="12">
    <xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="left" vertical="top" wrapText="1"/></xf>
    <xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="justify" vertical="top" wrapText="1"/></xf>
    <xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="justify" vertical="top" wrapText="1"/></xf>
    <xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>
    <xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>
    <xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>
    <xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center" wrapText="1"/></xf>
    <xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>
    <xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center" wrapText="1"/></xf>
    <xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>
    <xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="justify" vertical="top" wrapText="1"/></xf>
    <xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>
  </cellXfs>
  <cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>
</styleSheet>`,g=`<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <sheetViews><sheetView workbookViewId="0" showGridLines="0"/></sheetViews>
  <sheetFormatPr defaultRowHeight="20"/>
  <cols>
    <col min="1" max="1" width="10" customWidth="1"/>
    <col min="2" max="2" width="46" customWidth="1"/>
    <col min="3" max="3" width="22" customWidth="1"/>
    <col min="4" max="4" width="24" customWidth="1"/>
  </cols>
  <sheetData>${u}</sheetData>
  ${h}
  <pageMargins left="0.6" right="0.6" top="0.7" bottom="0.7" header="0.3" footer="0.3"/>
  <pageSetup paperSize="9" orientation="portrait" fitToWidth="1" fitToHeight="0"/>
</worksheet>`;return j([{name:"[Content_Types].xml",content:`<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
  <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
  <Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>
</Types>`},{name:"_rels/.rels",content:`<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>`},{name:"xl/workbook.xml",content:`<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <sheets><sheet name="Note &amp; Summary" sheetId="1" r:id="rId1"/></sheets>
</workbook>`},{name:"xl/_rels/workbook.xml.rels",content:`<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
  <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>
</Relationships>`},{name:"xl/styles.xml",content:y},{name:"xl/worksheets/sheet1.xml",content:g}])}function te(e,n){const l=J(e);M(l,"application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",n)}function Y(e){const n=$.find(i=>i.value===e.font)||$[0],l=n.fontFamily,o=i=>D(i,n.value),a=`<w:rFonts w:ascii="${F(l)}" w:hAnsi="${F(l)}" w:cs="${F(l)}"/>`,r=(i,{bold:p=!1,align:w="both",size:t=24,spaceBefore:d=0,spaceAfter:x=120}={})=>{const b=String(i??"").split(`
`).map((v,B)=>{const L=B>0?"<w:br/>":"";return`<w:r><w:rPr>${a}${p?"<w:b/><w:bCs/>":""}<w:sz w:val="${t}"/><w:szCs w:val="${t}"/></w:rPr>${L}<w:t xml:space="preserve">${F(o(v))}</w:t></w:r>`}).join("");return`<w:p><w:pPr><w:jc w:val="${w}"/><w:spacing w:before="${d}" w:after="${x}" w:line="276" w:lineRule="auto"/></w:pPr>${b}</w:p>`},c=(i,{widthDxa:p,align:w="left",bold:t=!1,shading:d=null,size:x=22}={})=>{const k=d?`<w:shd w:val="clear" w:color="auto" w:fill="${d}"/>`:"";return`<w:tc>
          <w:tcPr>
            <w:tcW w:w="${p}" w:type="dxa"/>
            ${k}
            <w:vAlign w:val="center"/>
          </w:tcPr>
          <w:p>
            <w:pPr><w:jc w:val="${w}"/><w:spacing w:before="40" w:after="40"/></w:pPr>
            <w:r>
              <w:rPr>${a}${t?"<w:b/><w:bCs/>":""}<w:sz w:val="${x}"/><w:szCs w:val="${x}"/></w:rPr>
              <w:t xml:space="preserve">${F(o(i))}</w:t>
            </w:r>
          </w:p>
        </w:tc>`},m=(i,p,w)=>{const t=[900,4438,2200,2100],d=`<w:tr><w:trPr><w:tblHeader/></w:trPr>${i.map((b,v)=>c(b,{widthDxa:t[v],align:"center",bold:!0,shading:"F1F5F9"})).join("")}</w:tr>`,x=p.map((b,v)=>`<w:tr>${[c(U(v+1),{widthDxa:t[0],align:"center"}),c(b.label,{widthDxa:t[1],align:"left"}),c(S(b.amount),{widthDxa:t[2],align:"right"}),c(b.comment||"",{widthDxa:t[3],align:"left"})].join("")}</w:tr>`).join(""),k=w.map(b=>`<w:tr>${[c("",{widthDxa:t[0],align:"center",bold:!0,shading:"F8FAFC"}),c(b.label,{widthDxa:t[1],align:"left",bold:!0,shading:"F8FAFC"}),c(S(b.amount),{widthDxa:t[2],align:"right",bold:!0,shading:"F8FAFC"}),c("",{widthDxa:t[3],align:"left",bold:!0,shading:"F8FAFC"})].join("")}</w:tr>`).join("");return`<w:tbl>
          <w:tblPr>
            <w:tblW w:w="9638" w:type="dxa"/>
            <w:tblBorders>
              <w:top w:val="single" w:sz="4" w:space="0" w:color="334155"/>
              <w:left w:val="single" w:sz="4" w:space="0" w:color="334155"/>
              <w:bottom w:val="single" w:sz="4" w:space="0" w:color="334155"/>
              <w:right w:val="single" w:sz="4" w:space="0" w:color="334155"/>
              <w:insideH w:val="single" w:sz="4" w:space="0" w:color="334155"/>
              <w:insideV w:val="single" w:sz="4" w:space="0" w:color="334155"/>
            </w:tblBorders>
            <w:tblCellMar>
              <w:top w:w="60" w:type="dxa"/>
              <w:left w:w="100" w:type="dxa"/>
              <w:bottom w:w="60" w:type="dxa"/>
              <w:right w:w="100" w:type="dxa"/>
            </w:tblCellMar>
          </w:tblPr>
          <w:tblGrid>${t.map(b=>`<w:gridCol w:w="${b}"/>`).join("")}</w:tblGrid>
          ${d}
          ${x}
          ${k}
        </w:tbl>`},f=[];String(e.subject1||"").trim()&&f.push(r(e.subject1.trim(),{bold:!0,align:"both",size:26,spaceAfter:140})),String(e.introLine||"").trim()&&f.push(r(e.introLine.trim(),{bold:!1,align:"both",size:24,spaceAfter:120})),f.push(m(["ক্রমিক","খাতভিত্তিক বেতন-ভাতাদির বিবরণ","টাকার পরিমাণ","মন্তব্য"],e.allowanceRows||[],[{label:"মোট বেতন-ভাতাদি",amount:e.grossTotal}])),f.push('<w:p><w:pPr><w:spacing w:before="80" w:after="80"/></w:pPr></w:p>'),f.push(m(["ক্রমিক","বিভিন্ন তহবিলে কর্তনাদির বিবরণ","টাকার পরিমাণ","মন্তব্য"],e.deductionRows||[],[{label:"সর্বমোট কর্তনাদি",amount:e.deductionTotal},{label:"নীট পরিশোধযোগ্য",amount:e.netPayable}])),String(e.netPayableLine||"").trim()&&f.push(r(e.netPayableLine.trim(),{bold:!0,align:"both",size:24,spaceBefore:140,spaceAfter:140})),String(e.postTableParagraph||"").trim()&&f.push(r(e.postTableParagraph.trim(),{bold:!1,align:"both",size:24,spaceBefore:60,spaceAfter:180})),String(e.bankAdviceSubject||"").trim()&&f.push(r(e.bankAdviceSubject.trim(),{bold:!0,align:"both",size:25,spaceBefore:120,spaceAfter:100})),String(e.bankAdviceParagraph||"").trim()&&f.push(r(e.bankAdviceParagraph.trim(),{bold:!1,align:"both",size:24,spaceBefore:40,spaceAfter:160}));for(const i of e.extraParagraphs||[]){const p=String(i?.text??i??"").trim();p&&f.push(r(p,{bold:!1,align:"both",size:24,spaceBefore:60,spaceAfter:160}))}const s=(e.signatures||[]).map(i=>String(i||"").trim()).filter(Boolean);if(s.length>0){const i=[];for(let p=0;p<s.length;p+=2){const w=s[p],t=s[p+1]||"";i.push(`<w:tr>
              <w:tc><w:tcPr><w:tcW w:w="4819" w:type="dxa"/></w:tcPr>${r(w,{bold:!0,align:"center",size:22,spaceBefore:480,spaceAfter:80})}</w:tc>
              <w:tc><w:tcPr><w:tcW w:w="4819" w:type="dxa"/></w:tcPr>${t?r(t,{bold:!0,align:"center",size:22,spaceBefore:480,spaceAfter:80}):"<w:p/>"}</w:tc>
            </w:tr>`)}f.push(`<w:tbl>
          <w:tblPr>
            <w:tblW w:w="9638" w:type="dxa"/>
            <w:tblBorders>
              <w:top w:val="none" w:sz="0" w:space="0" w:color="auto"/>
              <w:left w:val="none" w:sz="0" w:space="0" w:color="auto"/>
              <w:bottom w:val="none" w:sz="0" w:space="0" w:color="auto"/>
              <w:right w:val="none" w:sz="0" w:space="0" w:color="auto"/>
              <w:insideH w:val="none" w:sz="0" w:space="0" w:color="auto"/>
              <w:insideV w:val="none" w:sz="0" w:space="0" w:color="auto"/>
            </w:tblBorders>
          </w:tblPr>
          <w:tblGrid><w:gridCol w:w="4819"/><w:gridCol w:w="4819"/></w:tblGrid>
          ${i.join("")}
        </w:tbl>`)}const u=`<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:body>
    ${f.join(`
`)}
    <w:sectPr>
      <w:pgSz w:w="11906" w:h="16838"/>
      <w:pgMar w:top="1080" w:right="1134" w:bottom="1080" w:left="1134" w:header="720" w:footer="720" w:gutter="0"/>
    </w:sectPr>
  </w:body>
</w:document>`,h=`<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:docDefaults>
    <w:rPrDefault>
      <w:rPr>
        ${a}
        <w:sz w:val="24"/>
        <w:szCs w:val="24"/>
      </w:rPr>
    </w:rPrDefault>
  </w:docDefaults>
</w:styles>`;return j([{name:"[Content_Types].xml",content:`<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>
  <Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>
</Types>`},{name:"_rels/.rels",content:`<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>
</Relationships>`},{name:"word/document.xml",content:u},{name:"word/styles.xml",content:h},{name:"word/_rels/document.xml.rels",content:`<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>
</Relationships>`}])}function ne(e,n){const l=Y(e);M(l,"application/vnd.openxmlformats-officedocument.wordprocessingml.document",n)}export{Z as B,$ as F,ee as a,te as b,ne as c,q as d,Q as e,S as f,U as t,G as u};
