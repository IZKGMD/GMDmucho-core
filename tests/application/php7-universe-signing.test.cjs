const test=require('node:test');
const assert=require('node:assert/strict');
const {webcrypto,createHash}=require('node:crypto');
const {signCatalog}=require('../../public/assets/php7-universe.js');

test('PHP7 browser signs protocol v1 using standard nonextractable Ed25519 key',async()=>{
    const pair=await webcrypto.subtle.generateKey({name:'Ed25519'},false,['sign','verify']);
    assert.equal(pair.privateKey.extractable,false);
    const levels=[{id:1,name:'Public',game_version:22,length:3,stars:7}];
    const envelope=await signCatalog(webcrypto,pair,{ok:true,issued_at:1700000000,levels});
    const payload=Buffer.from(envelope.payload,'base64');
    const signature=Buffer.from(envelope.signature,'base64');
    const publicKey=Buffer.from(await webcrypto.subtle.exportKey('raw',pair.publicKey));
    assert.deepEqual(JSON.parse(payload),{version:1,peer_id:createHash('sha256').update(publicKey).digest('hex'),issued_at:1700000000,levels});
    assert.equal(signature.length,64);
    assert.equal(await webcrypto.subtle.verify('Ed25519',pair.publicKey,signature,payload),true);
    payload[0]^=1;
    assert.equal(await webcrypto.subtle.verify('Ed25519',pair.publicKey,signature,payload),false);
});

const {spawnSync}=require('node:child_process');
const path=require('node:path');
const fixture=path.join(__dirname,'universe-browser-interoperability.php');

function runPhp(mode,input) {
    const result=spawnSync('php',[fixture,mode],{input,encoding:'utf8',timeout:10000});
    assert.ifError(result.error);
    assert.equal(result.status,0,result.stderr);
    return result.stdout;
}

test('PHP7 export and browser Ed25519 interoperate with VPS and MegaSa1nt catalog',async()=>{
    const exported=JSON.parse(runPhp('export'));
    assert.deepEqual(exported,{ok:true,issued_at:1700000000,levels:[
        {id:1,name:'Public 星',game_version:22,length:3,stars:5},
    ]});
    const pair=await webcrypto.subtle.generateKey({name:'Ed25519'},false,['sign','verify']);
    const envelope=await signCatalog(webcrypto,pair,exported);
    const publicKey=Buffer.from(await webcrypto.subtle.exportKey('raw',pair.publicKey)).toString('base64');
    const result=runPhp('verify',JSON.stringify({envelope,public_key:publicKey}));
    assert.match(result,/MUCHO_UNIVERSE_BROWSER_INTEROP_OK/);
});
