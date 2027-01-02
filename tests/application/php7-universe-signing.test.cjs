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
