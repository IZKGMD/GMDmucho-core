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
  let gl=null,ctx=null,buffer=null,program=null;
  const data=new Float32Array(tris.length*18);
  let yaw=-Math.PI/4,pitch=.59,open=0,drag=null,spin=0,last=0,frame=0,visible=true;
  let lastPaint=-Infinity,resizeObserver=null,intersectionObserver=null,restoreTimer=0,suppressClickUntil=0;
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
      attach(gl.VERTEX_SHADER,'attribute vec3 p,c; varying vec3 color; void main(){color=c;gl_Position=vec4(p.xy,-p.z*.18,1.0);}');
      attach(gl.FRAGMENT_SHADER,'precision mediump float; varying vec3 color; void main(){gl_FragColor=vec4(color,1.0);}');
      gl.linkProgram(program);
      if(!gl.getProgramParameter(program,gl.LINK_STATUS))throw Error(gl.getProgramInfoLog(program));
      gl.useProgram(program);
      buffer=gl.createBuffer();
      if(!buffer)throw Error('Unable to allocate emblem buffer');
      gl.bindBuffer(gl.ARRAY_BUFFER,buffer);
      for(const [name,off] of [['p',0],['c',12]]){
        const loc=gl.getAttribLocation(program,name);
        if(loc<0)throw Error('Missing emblem attribute');
        gl.enableVertexAttribArray(loc);
        gl.vertexAttribPointer(loc,3,gl.FLOAT,false,24,off);
      }
      gl.enable(gl.DEPTH_TEST);
      gl.depthFunc(gl.LEQUAL);
      gl.clearColor(0,0,0,0);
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
      lastPaint=-Infinity;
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
      intersectionObserver=new IntersectionObserver(([entry])=>{visible=entry.isIntersecting;queue();});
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
    gl=null;buffer=null;program=null;
    try{ctx=canvas.getContext('2d');}catch(error){ctx=null;}
    if(!ctx){canvas.hidden=true;return false;}
    bindCanvas();
    canvas.hidden=false;
    resize();observe();queue();
    return true;
  }
  const clamp=x=>Math.max(0,Math.min(1,x));
  function paint(time){
    const cy=Math.cos(yaw),sy=Math.sin(yaw),cx=Math.cos(pitch),sx=Math.sin(pitch);
    const t=open*open*(3-2*open), gap=1.08*t;
    const size=.536/(1+.38*t);
    const painted=[];
    let pos=0;
    for(const {points,dir,m} of tris){
      const pts=points.map(([x,y,z])=>{
        if(dir){
          x+=dir[0]*gap;y+=dir[1]*gap;z+=dir[2]*gap;
        }else{
          const a=motion.matches?0:time*.0014;
          [x,z]=[x*Math.cos(a)-z*Math.sin(a),z*Math.cos(a)+x*Math.sin(a)];
        }
        const u=x*cy+z*sy,w=z*cy-x*sy;
        return [u,y*cx-w*sx,y*sx+w*cx];
      });
      const [a,b,c]=pts;
      const u=b[0]-a[0],v=b[1]-a[1],w=b[2]-a[2],i=c[0]-a[0],j=c[1]-a[1],k=c[2]-a[2];
      let nx=v*k-w*j,ny=w*i-u*k,nz=u*j-v*i;
      const len=(nz<0?-1:1)*Math.hypot(nx,ny,nz)||1;
      nx/=len;ny/=len;nz/=len;
      const key=clamp(-nx*.4+ny*.65+nz*.64);
      const rim=Math.pow(1-nz,3);
      const shine=Math.pow(clamp(-nx*.25+ny*.43+nz*.867),18);
      const projected=pts.map(([x,y,z])=>{
        const f=size*8/(8-z);
        const band=Math.pow(.5+.5*Math.cos(8*(x*.34+y*.24+ny+nx*.65)+.8),6);
        const light=.42+.39*key+.2*band+.32*shine+.22*rim;
        const rgb=[
          [light*.97,light*.95,light+.09],
          [.09+key*.13+rim*.3,.05+key*.08,.22+key*.26+rim*.5],
          [.74+key*.24,.19+key*.33,1],
          [.55+.48*key+.35*band,.46+.48*key+.35*band,.84+.34*key],
          [.42+key*.59,.1+key*.84,1]
        ][m];
        if(gl){data[pos++]=x*f;data[pos++]=y*f;data[pos++]=z;for(const value of rgb)data[pos++]=value;}
        return [x*f,y*f,z,rgb];
      });
      if(ctx)painted.push({projected,depth:a[2]+b[2]+c[2]});
    }
    if(gl&&!gl.isContextLost()){
      gl.viewport(0,0,canvas.width,canvas.height);
      gl.clear(gl.COLOR_BUFFER_BIT|gl.DEPTH_BUFFER_BIT);
      gl.bufferData(gl.ARRAY_BUFFER,data,gl.DYNAMIC_DRAW);
      gl.drawArrays(gl.TRIANGLES,0,data.length/6);
    }else if(ctx){
      const s=canvas.width/2;
      ctx.setTransform(s,0,0,-s,s,s);
      ctx.clearRect(-1,-1,2,2);
      for(const {projected} of painted.sort((a,b)=>a.depth-b.depth)){
        ctx.fillStyle=ctx.strokeStyle='rgb('+projected[0][3].map(x=>Math.round(clamp(x)*255)).join(',')+')';
        ctx.lineWidth=.75/s;ctx.beginPath();
        for(const [x,y] of projected)ctx.lineTo(x,y);
        ctx.closePath();ctx.fill();ctx.stroke();
      }
    }
  }
  function queue(){
    if(!frame&&visible&&!document.hidden&&!canvas.hidden&&(ctx||(gl&&!gl.isContextLost())))frame=requestAnimationFrame(draw);
  }
  function draw(time){
    frame=0;
    if(canvas.hidden||document.hidden||!visible)return;
    const interval=coarse.matches?1000/30:0;
    const dt=Math.min(48,last?time-last:16);last=time;
    const target=Number(panel.open);
    open=motion.matches?target:clamp(open+Math.sign(target-open)*dt/590);
    if(!drag&&!motion.matches){yaw+=spin*dt;spin*=Math.exp(-dt/210);}
    const needsPaint=time-lastPaint>=interval-1||motion.matches;
    if(needsPaint){resize();paint(time);lastPaint=time;}
    if(!motion.matches&&(open!==target||target||Math.abs(spin)>.00003||!needsPaint))queue();
  }
  function pointerDown(e){
    if(!e.isPrimary||(e.pointerType==='mouse'&&e.button!==0))return;
    drag={id:e.pointerId,x:e.clientX,y:e.clientY,yaw,pitch,moved:false};
    spin=0;
    try{canvas.setPointerCapture(e.pointerId);}catch(error){}
  }
  function pointerMove(e){
    if(!drag||drag.id!==e.pointerId)return;
    const dx=e.clientX-drag.x,dy=e.clientY-drag.y;
    if(!drag.moved&&Math.hypot(dx,dy)<6)return;
    drag.moved=true;
    const next=drag.yaw+dx*.014;
    spin=Math.max(-.006,Math.min(.006,(next-yaw)/22));
    yaw=next;pitch=Math.max(-1.48,Math.min(1.48,drag.pitch+dy*.014));
    lastPaint=-Infinity;queue();
  }
  function pointerEnd(e){
    if(!drag||drag.id!==e.pointerId)return;
    if(drag.moved||e.type==='pointercancel')suppressClickUntil=performance.now()+500;
    if(e.type==='pointercancel')spin=0;
    drag=null;
    queue();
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
      canvas.hidden=true;drag=null;spin=0;
      if(frame)cancelAnimationFrame(frame);
      frame=0;
      restoreTimer=setTimeout(()=>{if(gl&&gl.isContextLost())fallback2d();},1000);
    });
    canvas.addEventListener('webglcontextrestored',e=>{
      if(e.currentTarget!==canvas||!gl)return;
      clearTimeout(restoreTimer);
      try{
        initGl();canvas.hidden=false;resize();observe();queue();
      }catch(error){fallback2d();}
    });
  }
  summary.addEventListener('click',e=>{
    if(performance.now()<suppressClickUntil&&(e.target===canvas||e.target===summary)){
      e.preventDefault();e.stopPropagation();
    }
  },true);
  panel.addEventListener('toggle',()=>{lastPaint=-Infinity;queue();});
  const onChange=()=>{lastPaint=-Infinity;resize();queue();};
  for(const query of [motion,coarse]){
    if(query.addEventListener)query.addEventListener('change',onChange);
    else if(query.addListener)query.addListener(onChange);
  }
  window.addEventListener('resize',onChange,{passive:true});
  document.addEventListener('visibilitychange',()=>{
    if(document.hidden&&frame){cancelAnimationFrame(frame);frame=0;}
    else{last=0;queue();}
  });
  try{
    gl=canvas.getContext('webgl',{alpha:true,antialias:!coarse.matches,premultipliedAlpha:true,powerPreference:'low-power'});
    if(!gl){fallback2d();return;}
    initGl();bindCanvas();canvas.hidden=false;resize();observe();paint(0);
  }catch(error){fallback2d();}
})();
