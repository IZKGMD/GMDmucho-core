const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const root = path.join(__dirname,'../..');
const { buildSteps, wasSeen, remember, positionPanel } = require('../../public/admin/admin-tour.js');

test('restricted administrators only see available tools', () => {
    const steps = buildSteps(['dashboard','levels'],false);
    assert.deepEqual(steps.filter(s => s.page).map(s => s.page),['dashboard','levels']);
    assert.equal(steps[0].title,'Welcome to MuchoCore');
    assert.equal(steps.at(-1).title,'You are ready');
});
test('full owner tour includes Universe and quick navigation', () => {
    const steps = buildSteps(['dashboard','players','rating','demonlist','universe','settings'],true);
    assert.ok(steps.some(s => s.page === 'universe'));
    assert.ok(steps.some(s => s.selector === '#commandLauncher'));
});
test('skip state persists independently per administrator and storage failures are safe', () => {
    const values = new Map();
    const broken = {getItem(){throw Error('disabled')},setItem(){throw Error('disabled')}};
    const working = {getItem:k=>values.get(k),setItem:(k,v)=>values.set(k,v)};
    assert.equal(wasSeen([broken,working],'account-a'),false);
    remember([broken,working],'account-a');
    assert.equal(wasSeen([broken,working],'account-a'),true);
    assert.equal(wasSeen([working],'account-b'),false);
    assert.doesNotThrow(()=>remember([broken],'account-a'));
});
test('panel stays on screen horizontally and vertically', () => {
    for (const [rect,w,h,vw,vh] of [
        [null,430,350,1440,900],
        [{left:15,right:230,top:300,bottom:342},430,310,1440,900],
        [{left:950,right:1200,top:15,bottom:60},430,310,1280,720],
        [{left:10,right:50,top:15,bottom:60},358,340,390,844],
        [null,328,460,360,600]
    ]) {
        const p = positionPanel(rect,w,h,vw,vh);
        assert.ok(p.left>=16 && p.left+w<=vw-16);
        assert.ok(p.top>=16 && p.top+h<=vh-16);
    }
});
test('authenticated styled shell has accessible skip and replay controls', () => {
    const markup = fs.readFileSync(path.join(root,'public/admin/core/admin-tour.php'),'utf8');
    const index = fs.readFileSync(path.join(root,'public/admin/index.php'),'utf8');
    assert.match(markup,/adminIsPlain\(\)/);
    assert.match(markup,/data-tour-skip>Skip tour/);
    assert.match(markup,/aria-labelledby="adminTourTitle"/);
    assert.match(index,/data-admin-tour-replay hidden/);
    assert.match(index,/admin-tour\.js\?v=1/);
    assert.match(index,/core\/admin-tour\.php/);
});
