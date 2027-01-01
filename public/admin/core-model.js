// Unit cube, six individually extruded metal plates, enamel inlays and a rotating core.
(() => {
  const panel = document.querySelector('.explore');
  if (!panel) return;
  let canvas = panel.querySelector('canvas');
  const summary = panel.querySelector('summary');
  if (!canvas || !summary) return;
  const coarse = matchMedia('(pointer: coarse)');
  const motion = matchMedia('(prefers-reduced-motion: reduce)');
  const letters = [
    [[0,100],[0,0],[21,0],[50,40],[79,0],[100,0],[100,100],[77,100],[77,41],[50,78],[23,41],[23,100]],
    [[0,0],[100,0],[100,40],[77,40],[77,22],[23,22],[23,78],[77,78],[77,60],[100,60],[100,100],[0,100]],
    [[0,0],[100,0],[100,37],[76,37],[76,22],[23,22],[23,78],[76,78],[76,62],[47,62],[47,42],[100,42],[100,100],[0,100]]
  ];
  const tris = [];
  const cross = (a,b,c) => (b[0]-a[0])*(c[1]-a[1])-(b[1]-a[1])*(c[0]-a[0]);
  function cap(poly, points, add) {
    const ids = poly.map((_,i)=>i);
    while (ids.length > 2) {
      const n = ids.length;
      const i = ids.findIndex((b,j)=>{
        const a = ids[(j+n-1)%n], c = ids[(j+1)%n];
        if (cross(poly[a],poly[b],poly[c]) <= 0) return false;
        return !ids.some(k=>k!==a && k!==b && k!==c &&
          cross(poly[a],poly[b],poly[k])>=0 && cross(poly[b],poly[c],poly[k])>=0 && cross(poly[c],poly[a],poly[k])>=0);
      });
      if (i<0) throw Error('Invalid emblem contour');
      add(points[ids[(i+n-1)%n]],points[ids[i]],points[ids[(i+1)%n]]);
      ids.splice(i,1);
    }
  }
  // Parallel offset of adjacent edges keeps diagonal letter strokes bevelled too.
  function inset(poly,d) {
    const normals=poly.map(([x,y],i)=>{
      const [u,v]=poly[(i+1)%poly.length], len=Math.hypot(u-x,v-y);
      return [(y-v)/len,(u-x)/len];
    });
    return poly.map(([x,y],i)=>{
      const [a,b]=normals[(i+poly.length-1)%poly.length], [u,v]=normals[i];
      const f=d/(1+a*u+b*v);
      return [x+(a+u)*f,y+(b+v)*f];
    });
  }
  const axes = [
    (x,y,z)=>[x,y,z], (x,y,z)=>[z,y,-x], (x,y,z)=>[-y,z,-x],
    (x,y,z)=>[-x,y,-z], (x,y,z)=>[-z,y,x], (x,y,z)=>[x,-z,y]
  ];
  axes.forEach((axis,id)=>{
    const dir=axis(0,0,1);
    function solid(poly,base,top,bevel,material) {
      const ring=(shape,height)=>shape.map(([x,y])=>axis((x-50)*.0176,(50-y)*.0176,height));
      const back=ring(poly,base), mid=ring(poly,top-bevel), front=ring(inset(poly,bevel/.0176),top);
      const put=(a,b,c,m)=>tris.push({points:[a,b,c],dir,m});
      cap(poly,front,(a,b,c)=>put(a,b,c,material));
      cap(poly,back,(a,b,c)=>put(c,b,a,1));
      for(let i=0;i<poly.length;i++){
        const j=(i+1)%poly.length;
        for(const [lo,hi,m] of [[back,mid,material===0?1:material],[mid,front,material===0?3:material]]){
          put(lo[i],lo[j],hi[j],m);
          put(lo[i],hi[j],hi[i],m);
        }
      }
    }
    const plate=[[0,0],[100,0],[100,100],[0,100]];
    solid(plate,.79,.885,.035,1);
    solid(inset(plate,2),.885,.905,.01,2);
    solid(inset(plate,4),.905,.916,.008,1);
    solid(letters[id%3],.916,1.04,.035,0);
  });
  for (const x of [-1,1]) for(const y of [-1,1]) for(const z of [-1,1]){
    tris.push({points:[[x*.64,0,0],[0,y*.79,0],[0,0,z*.64]],dir:null,m:4});
  }
  const STRIDE=10;
  const VERTICES=tris.length*3;
  const mesh=new Float32Array(VERTICES*STRIDE);
  let offset=0;
  for(const {points,dir,m} of tris){
    const [a,b,c]=points;
    const ux=b[0]-a[0],uy=b[1]-a[1],uz=b[2]-a[2];
    const vx=c[0]-a[0],vy=c[1]-a[1],vz=c[2]-a[2];
    const nx=uy*vz-uz*vy,ny=uz*vx-ux*vz,nz=ux*vy-uy*vx;
    const length=Math.hypot(nx,ny,nz)||1;
    for(const point of points){
      mesh[offset++]=point[0];mesh[offset++]=point[1];mesh[offset++]=point[2];
      mesh[offset++]=nx/length;mesh[offset++]=ny/length;mesh[offset++]=nz/length;
      mesh[offset++]=dir?dir[0]:0;mesh[offset++]=dir?dir[1]:0;mesh[offset++]=dir?dir[2]:0;
      mesh[offset++]=m;
    }
  }
  tris.length=0;
  const VERTEX_SHADER=`
    attribute vec3 aPosition,aNormal,aDirection;
    attribute float aMaterial;
    uniform mat3 uRotation;
    uniform vec2 uCrystal;
    uniform float uGap,uScale;
    varying vec3 color;
    vec3 rotateCrystal(vec3 p){
      return vec3(p.x*uCrystal.x-p.z*uCrystal.y,p.y,p.z*uCrystal.x+p.x*uCrystal.y);
    }
    void main(){
      vec3 p=aPosition+aDirection*uGap;
      vec3 n=aNormal;
      if(aMaterial>3.5){p=rotateCrystal(p);n=rotateCrystal(n);}
      p=uRotation*p;
      n=uRotation*n;
      if(n.z<0.0)n=-n;
      float key=clamp(dot(n,vec3(-.4,.65,.64)),0.0,1.0);
      float rim=pow(clamp(1.0-n.z,0.0,1.0),3.0);
      float shine=pow(clamp(dot(n,vec3(-.25,.43,.867)),0.0,1.0),18.0);
      float band=pow(clamp(.5+.5*cos(8.0*(p.x*.34+p.y*.24+n.y+n.x*.65)+.8),0.0,1.0),6.0);
      float light=.42+.39*key+.2*band+.32*shine+.22*rim;
      if(aMaterial<.5)color=vec3(light*.97,light*.95,light+.09);
      else if(aMaterial<1.5)color=vec3(.09+key*.13+rim*.3,.05+key*.08,.22+key*.26+rim*.5);
      else if(aMaterial<2.5)color=vec3(.74+key*.24,.19+key*.33,1.0);
      else if(aMaterial<3.5)color=vec3(.55+.48*key+.35*band,.46+.48*key+.35*band,.84+.34*key);
      else color=vec3(.42+key*.59,.1+key*.84,1.0);
      float f=uScale*8.0/(8.0-p.z);
      gl_Position=vec4(p.xy*f,-p.z*.18,1.0);
    }`;
  const FRAGMENT_SHADER='precision mediump float; varying vec3 color; void main(){gl_FragColor=vec4(color,1.0);}';
  let gl=null,ctx=null,buffer=null,program=null,uniforms=null;
  const rotation=new Float32Array(9);
  const projected=new Float32Array(VERTICES*2);
  const depths=new Float32Array(VERTICES/3);
  const colors=new Uint8Array(VERTICES);
  const order=Array.from({length:VERTICES/3},(_,i)=>i);
  const depthOrder=(a,b)=>depths[a]-depths[b];
  let yaw=-Math.PI/4,pitch=.59,targetYaw=yaw,targetPitch=pitch,open=0,crystalAngle=0;
  let drag=null,spinYaw=0,spinPitch=0,last=0,frame=0,visible=true;
  let lastPaint=-Infinity,resizeObserver=null,intersectionObserver=null,restoreTimer=0,suppressClickUntil=0,dirty=true;
  const clamp=x=>Math.max(0,Math.min(1,x));
  const limitPitch=x=>Math.max(-1.48,Math.min(1.48,x));
  function initGl(){
    program=gl.createProgram();
    const shaders=[];
    function attach(type,code){
      const shader=gl.createShader(type);
      if(!shader)throw Error('Unable to allocate emblem shader');
      shaders.push(shader);
      gl.shaderSource(shader,code);
      gl.compileShader(shader);
      if(!gl.getShaderParameter(shader,gl.COMPILE_STATUS))throw Error(gl.getShaderInfoLog(shader));
      gl.attachShader(program,shader);
    }
    try{
      attach(gl.VERTEX_SHADER,VERTEX_SHADER);
      attach(gl.FRAGMENT_SHADER,FRAGMENT_SHADER);
      gl.linkProgram(program);
      if(!gl.getProgramParameter(program,gl.LINK_STATUS))throw Error(gl.getProgramInfoLog(program));
      gl.useProgram(program);
      buffer=gl.createBuffer();
      if(!buffer)throw Error('Unable to allocate emblem buffer');
      gl.bindBuffer(gl.ARRAY_BUFFER,buffer);
      gl.bufferData(gl.ARRAY_BUFFER,mesh,gl.STATIC_DRAW);
      for(const [name,size,off] of [['aPosition',3,0],['aNormal',3,12],['aDirection',3,24],['aMaterial',1,36]]){
        const loc=gl.getAttribLocation(program,name);
        if(loc<0)throw Error('Missing emblem attribute');
        gl.enableVertexAttribArray(loc);
        gl.vertexAttribPointer(loc,size,gl.FLOAT,false,STRIDE*4,off);
      }
      uniforms={
        rotation:gl.getUniformLocation(program,'uRotation'),
        crystal:gl.getUniformLocation(program,'uCrystal'),
        gap:gl.getUniformLocation(program,'uGap'),
        scale:gl.getUniformLocation(program,'uScale')
      };
      gl.enable(gl.DEPTH_TEST);
      gl.depthFunc(gl.LEQUAL);
      gl.clearColor(0,0,0,0);
      gl.viewport(0,0,canvas.width,canvas.height);
    }finally{
      for(const shader of shaders)gl.deleteShader(shader);
    }
  }
  function resize(){
    if(canvas.hidden)return;
    const css=Math.min(canvas.clientWidth,canvas.clientHeight);
    if(!css)return;
    const dpr=Math.min(window.devicePixelRatio||1,coarse.matches?1.5:2);
    const limit=coarse.matches?480:768;
    const side=Math.max(1,Math.min(limit,Math.round(css*dpr)));
    if(canvas.width!==side||canvas.height!==side){
      canvas.width=side;canvas.height=side;
      if(gl&&!gl.isContextLost())gl.viewport(0,0,side,side);
      dirty=true;lastPaint=-Infinity;
    }
  }
  function observe(){
    if(resizeObserver)resizeObserver.disconnect();
    if(intersectionObserver)intersectionObserver.disconnect();
    visible=true;
    if(typeof ResizeObserver==='function'){
      resizeObserver=new ResizeObserver(()=>{resize();queue();});
      resizeObserver.observe(canvas);
    }
    if(typeof IntersectionObserver==='function'){
      intersectionObserver=new IntersectionObserver(([entry])=>{visible=entry.isIntersecting;if(visible){last=0;dirty=true;queue();}});
      intersectionObserver.observe(canvas);
    }
  }
  function fallback2d(){
    clearTimeout(restoreTimer);
    const old=canvas;
    if(gl&&!gl.isContextLost()){
      if(buffer)gl.deleteBuffer(buffer);
      if(program)gl.deleteProgram(program);
    }
    if(gl||buffer||program){
      canvas=old.cloneNode(false);
      delete canvas.dataset.modelBound;
      old.replaceWith(canvas);
    }
    gl=null;buffer=null;program=null;uniforms=null;dirty=true;
    try{ctx=canvas.getContext('2d');}catch(error){ctx=null;}
    if(!ctx){canvas.hidden=true;return false;}
    bindCanvas();
    canvas.hidden=false;
    resize();observe();queue();
    return true;
  }
  function setRotation(){
    const cy=Math.cos(yaw),sy=Math.sin(yaw),cx=Math.cos(pitch),sx=Math.sin(pitch);
    rotation[0]=cy;rotation[1]=sy*sx;rotation[2]=-sy*cx;
    rotation[3]=0;rotation[4]=cx;rotation[5]=sx;
    rotation[6]=sy;rotation[7]=-cy*sx;rotation[8]=cy*cx;
  }
  function paintFallback(gap,size,cc,cs){
    const r=rotation;
    for(let i=0;i<order.length;i++){
      const base=i*3*STRIDE,m=mesh[base+9];
      let nx=mesh[base+3],ny=mesh[base+4],nz=mesh[base+5];
      if(m===4){const x=nx;nx=x*cc-nz*cs;nz=nz*cc+x*cs;}
      let a=r[0]*nx+r[3]*ny+r[6]*nz,b=r[1]*nx+r[4]*ny+r[7]*nz,c=r[2]*nx+r[5]*ny+r[8]*nz;
      if(c<0){a=-a;b=-b;c=-c;}
      const key=clamp(-a*.4+b*.65+c*.64),rim=Math.pow(clamp(1-c),3),shine=Math.pow(clamp(-a*.25+b*.43+c*.867),18);
      let depth=0;
      for(let j=0;j<3;j++){
        const vi=i*3+j,k=vi*STRIDE;
        let x=mesh[k]+mesh[k+6]*gap,y=mesh[k+1]+mesh[k+7]*gap,z=mesh[k+2]+mesh[k+8]*gap;
        if(m===4){const u=x;x=u*cc-z*cs;z=z*cc+u*cs;}
        const u=r[0]*x+r[3]*y+r[6]*z,v=r[1]*x+r[4]*y+r[7]*z,w=r[2]*x+r[5]*y+r[8]*z;
        const f=size*8/(8-w);
        projected[vi*2]=u*f;projected[vi*2+1]=v*f;depth+=w;
        if(j!==0)continue;
        const band=Math.pow(clamp(.5+.5*Math.cos(8*(u*.34+v*.24+b+a*.65)+.8)),6);
        const light=.42+.39*key+.2*band+.32*shine+.22*rim;
        let red,green,blue;
        switch(m){
          case 0:red=light*.97;green=light*.95;blue=light+.09;break;
          case 1:red=.09+key*.13+rim*.3;green=.05+key*.08;blue=.22+key*.26+rim*.5;break;
          case 2:red=.74+key*.24;green=.19+key*.33;blue=1;break;
          case 3:red=.55+.48*key+.35*band;green=.46+.48*key+.35*band;blue=.84+.34*key;break;
          default:red=.42+key*.59;green=.1+key*.84;blue=1;
        }
        colors[i*3]=Math.round(clamp(red)*255);colors[i*3+1]=Math.round(clamp(green)*255);colors[i*3+2]=Math.round(clamp(blue)*255);
      }
      depths[i]=depth;
    }
    const scale=canvas.width/2;
    ctx.setTransform(scale,0,0,-scale,scale,scale);
    ctx.clearRect(-1,-1,2,2);
    ctx.lineWidth=.75/scale;
    order.sort(depthOrder);
    for(const i of order){
      const p=i*6,k=i*3;
      ctx.fillStyle=ctx.strokeStyle='rgb('+colors[k]+','+colors[k+1]+','+colors[k+2]+')';
      ctx.beginPath();
      ctx.moveTo(projected[p],projected[p+1]);
      ctx.lineTo(projected[p+2],projected[p+3]);
      ctx.lineTo(projected[p+4],projected[p+5]);
      ctx.closePath();ctx.fill();ctx.stroke();
    }
  }
  function paint(){
    setRotation();
    const t=open*open*(3-2*open),gap=1.08*t,size=.536/(1+.38*t);
    const cc=Math.cos(crystalAngle),cs=Math.sin(crystalAngle);
    if(gl&&!gl.isContextLost()){
      gl.clear(gl.COLOR_BUFFER_BIT|gl.DEPTH_BUFFER_BIT);
      gl.uniformMatrix3fv(uniforms.rotation,false,rotation);
      gl.uniform2f(uniforms.crystal,cc,cs);
      gl.uniform1f(uniforms.gap,gap);
      gl.uniform1f(uniforms.scale,size);
      gl.drawArrays(gl.TRIANGLES,0,VERTICES);
    }else if(ctx){paintFallback(gap,size,cc,cs);}
  }
  function queue(){
    if(!frame&&visible&&!document.hidden&&!canvas.hidden&&(ctx||(gl&&!gl.isContextLost())))frame=requestAnimationFrame(draw);
  }
  function draw(time){
    frame=0;
    if(canvas.hidden||document.hidden||!visible)return;
    const dt=Math.min(48,last?time-last:16);last=time;
    const reduced=motion.matches,target=Number(panel.open);
    const previousOpen=open;
    open=reduced?target:clamp(open+Math.sign(target-open)*dt/500);
    if(open!==previousOpen)dirty=true;
    if(!reduced){
      if(!drag){
        const decay=Math.exp(-dt/235);
        const drift=235*(1-decay);
        targetYaw+=spinYaw*drift;
        const nextPitch=limitPitch(targetPitch+spinPitch*drift);
        if(nextPitch===targetPitch&&Math.abs(spinPitch)>0)spinPitch=0;
        targetPitch=nextPitch;
        spinYaw*=decay;spinPitch*=decay;
        if(Math.abs(spinYaw)<.00003)spinYaw=0;
        if(Math.abs(spinPitch)<.00003)spinPitch=0;
      }
    }else{spinYaw=0;spinPitch=0;}
    const ease=reduced?1:1-Math.exp(-dt/24);
    const dy=targetYaw-yaw,dp=targetPitch-pitch;
    if(dy||dp){
      yaw=Math.abs(dy)<.0002?targetYaw:yaw+dy*ease;
      pitch=Math.abs(dp)<.0002?targetPitch:pitch+dp*ease;
      dirty=true;
    }
    if(!reduced&&open>0){crystalAngle=(crystalAngle+dt*.0014)%(2*Math.PI);dirty=true;}
    // The WebGL path follows the display refresh; the software path alone is capped.
    if(dirty&&(!ctx||time-lastPaint>=1000/30-1||reduced)){
      paint();lastPaint=time;dirty=false;
    }
    if(dirty||(!reduced&&(open!==target||target||spinYaw||spinPitch||yaw!==targetYaw||pitch!==targetPitch)))queue();
    else last=0;
  }
  function pointerDown(e){
    if(!e.isPrimary||(e.pointerType==='mouse'&&e.button!==0))return;
    targetYaw=yaw;targetPitch=pitch;spinYaw=0;spinPitch=0;
    const sensitivity=2.2/Math.max(140,Math.min(300,canvas.clientWidth));
    drag={id:e.pointerId,x:e.clientX,y:e.clientY,yaw,pitch,moved:false,sensitivity,lastTime:performance.now()};
    try{canvas.setPointerCapture(e.pointerId);}catch(error){}
  }
  function pointerMove(e){
    if(!drag||drag.id!==e.pointerId)return;
    const dx=e.clientX-drag.x,dy=e.clientY-drag.y;
    if(!drag.moved&&Math.hypot(dx,dy)<6)return;
    drag.moved=true;
    const nextYaw=drag.yaw+dx*drag.sensitivity,nextPitch=limitPitch(drag.pitch+dy*drag.sensitivity);
    const now=performance.now(),dt=Math.max(8,Math.min(80,now-drag.lastTime));
    const maxSpeed=.009;
    const vx=Math.max(-maxSpeed,Math.min(maxSpeed,(nextYaw-targetYaw)/dt));
    const vy=Math.max(-maxSpeed,Math.min(maxSpeed,(nextPitch-targetPitch)/dt));
    spinYaw=spinYaw*.35+vx*.65;spinPitch=spinPitch*.35+vy*.65;
    targetYaw=nextYaw;targetPitch=nextPitch;drag.lastTime=now;
    dirty=true;queue();
  }
  function pointerEnd(e){
    if(!drag||drag.id!==e.pointerId)return;
    if(drag.moved||e.type==='pointercancel')suppressClickUntil=performance.now()+500;
    if(e.type==='pointercancel'||!drag.moved||performance.now()-drag.lastTime>90||motion.matches){spinYaw=0;spinPitch=0;}
    drag=null;dirty=true;queue();
  }
  function bindCanvas(){
    if(canvas.dataset.modelBound)return;
    canvas.dataset.modelBound='1';
    canvas.addEventListener('pointerdown',pointerDown);
    canvas.addEventListener('pointermove',pointerMove);
    canvas.addEventListener('pointerup',pointerEnd);
    canvas.addEventListener('pointercancel',pointerEnd);
    canvas.addEventListener('lostpointercapture',pointerEnd);
    canvas.addEventListener('webglcontextlost',e=>{
      if(e.currentTarget!==canvas)return;
      e.preventDefault();
      canvas.hidden=true;drag=null;spinYaw=0;spinPitch=0;
      if(frame)cancelAnimationFrame(frame);
      frame=0;
      restoreTimer=setTimeout(()=>{if(gl&&gl.isContextLost())fallback2d();},1000);
    });
    canvas.addEventListener('webglcontextrestored',e=>{
      if(e.currentTarget!==canvas||!gl)return;
      clearTimeout(restoreTimer);
      try{
        initGl();canvas.hidden=false;dirty=true;resize();observe();queue();
      }catch(error){fallback2d();}
    });
  }
  summary.addEventListener('click',e=>{
    if(performance.now()<suppressClickUntil&&(e.target===canvas||e.target===summary)){
      e.preventDefault();e.stopPropagation();
    }
  },true);
  panel.addEventListener('toggle',()=>{dirty=true;lastPaint=-Infinity;queue();});
  const onChange=()=>{dirty=true;lastPaint=-Infinity;resize();queue();};
  for(const query of [motion,coarse]){
    if(query.addEventListener)query.addEventListener('change',onChange);
    else if(query.addListener)query.addListener(onChange);
  }
  window.addEventListener('resize',onChange,{passive:true});
  document.addEventListener('visibilitychange',()=>{
    if(document.hidden&&frame){cancelAnimationFrame(frame);frame=0;}
    else{last=0;dirty=true;queue();}
  });
  try{
    gl=canvas.getContext('webgl',{alpha:true,antialias:!coarse.matches,premultipliedAlpha:true,powerPreference:'low-power'});
    if(!gl){fallback2d();return;}
    initGl();bindCanvas();canvas.hidden=false;resize();observe();paint();dirty=false;
  }catch(error){fallback2d();}
})();
