/* Wrecklog 3D hull viewer: three.js, OrbitControls, glTF with Draco and meshopt. Exposes window.SV. */
import * as THREE from 'three';
import {OrbitControls} from 'three/addons/controls/OrbitControls.js';
import {RoomEnvironment} from 'three/addons/environments/RoomEnvironment.js';
import {GLTFLoader} from 'three/addons/loaders/GLTFLoader.js';
import {DRACOLoader} from 'three/addons/loaders/DRACOLoader.js';
import {MeshoptDecoder} from 'three/addons/libs/meshopt_decoder.module.js';

const reduce=matchMedia('(prefers-reduced-motion: reduce)').matches||document.documentElement.classList.contains('rm');
const L=6,V=(x,y,z)=>new THREE.Vector3(x,y,z),HDIR=V(1.12,.5,1.24).normalize();let HOME=HDIR.clone().multiplyScalar(L*1.74);
let ro=null,R,scene,cam,ctl,host,ship=null,marks=[],anim=null,hi=-1,active=false,auto=!reduce,loadId=0,gTex=null;
const cache=new Map();
/* hull models come from model.php, which caches EstamelGG's glTF conversions of the game files */
const draco=new DRACOLoader();draco.setDecoderPath((document.body.dataset.assets||'')+'assets/draco/');
const loader=new GLTFLoader();loader.setDRACOLoader(draco);loader.setMeshoptDecoder(MeshoptDecoder);

function glowTex(){if(gTex)return gTex;const c=document.createElement('canvas');c.width=c.height=64;const g=c.getContext('2d'),gr=g.createRadialGradient(32,32,0,32,32,32);
 gr.addColorStop(0,'rgba(255,255,255,1)');gr.addColorStop(.3,'rgba(255,255,255,.5)');gr.addColorStop(1,'rgba(255,255,255,0)');g.fillStyle=gr;g.fillRect(0,0,64,64);return gTex=new THREE.CanvasTexture(c)}

function init(el){host=el;
 try{R=new THREE.WebGLRenderer({antialias:true,alpha:true})}catch(e){return false}
 R.setPixelRatio(Math.min((window.devicePixelRatio||1)*1.25,2));R.outputColorSpace=THREE.SRGBColorSpace;R.toneMapping=THREE.ACESFilmicToneMapping;R.toneMappingExposure=1.18;
 R.domElement.className='gl';el.prepend(R.domElement);
 scene=new THREE.Scene();
 const pm=new THREE.PMREMGenerator(R);scene.environment=pm.fromScene(new RoomEnvironment(),.04).texture;scene.environmentIntensity=.7;
 cam=new THREE.PerspectiveCamera(32,1,.02,800);
 ctl=new OrbitControls(cam,R.domElement);ctl.enableDamping=true;ctl.dampingFactor=.07;ctl.rotateSpeed=.7;ctl.zoomSpeed=.9;ctl.autoRotate=auto;ctl.autoRotateSpeed=.5;ctl.minDistance=L*.12;ctl.maxDistance=L*4;
 ctl.addEventListener('start',()=>{anim=null});
 const key=new THREE.DirectionalLight(0xfff0dc,2.4);key.position.set(8,10,6);scene.add(key);
 const rim=new THREE.DirectionalLight(0x8cc8ff,2.1);rim.position.set(-9,3,-8);scene.add(rim);
 const und=new THREE.DirectionalLight(0x6a4a70,.6);und.position.set(0,-8,2);scene.add(und);
 scene.add(new THREE.AmbientLight(0x2a3846,.45));scene.add(new THREE.HemisphereLight(0x9cc4ff,0x2a1c14,.55));
 const n=1800,p=new Float32Array(n*3);let s=42;const r=()=>(s=s*16807%2147483647)/2147483647;
 for(let i=0;i<n;i++){const u=r()*2-1,a=r()*Math.PI*2,d=220+r()*140,q=Math.sqrt(1-u*u);p[i*3]=d*q*Math.cos(a);p[i*3+1]=d*u;p[i*3+2]=d*q*Math.sin(a)}
 const sg=new THREE.BufferGeometry();sg.setAttribute('position',new THREE.BufferAttribute(p,3));
 scene.add(new THREE.Points(sg,new THREE.PointsMaterial({color:0xcfe0ff,size:1.4,sizeAttenuation:false,transparent:true,opacity:.8,depthWrite:false})));
 ro=new ResizeObserver(size);ro.observe(el);size();
 cam.position.copy(HOME);ctl.update();
 requestAnimationFrame(loop);return true}
function size(){const w=host.clientWidth,h=host.clientHeight;if(!w||!h)return;R.setSize(w,h,false);cam.aspect=w/h;cam.updateProjectionMatrix()}

/* marker for a hardpoint: a flat ring and a soft glow */
function marker(){const g=new THREE.Group();
 const ring=new THREE.Mesh(new THREE.TorusGeometry(L*.022,L*.0035,8,32),new THREE.MeshBasicMaterial({color:0x8fd8f2,transparent:true,opacity:.55,toneMapped:false}));ring.rotation.x=Math.PI/2;g.add(ring);
 const sp=new THREE.Sprite(new THREE.SpriteMaterial({map:glowTex(),color:0x5fb4d6,blending:THREE.AdditiveBlending,depthWrite:false,transparent:true,opacity:.5}));sp.scale.setScalar(L*.06);g.add(sp);
 g.userData={ring,sp};return g}

/* sharper textures seen edge-on (anisotropic filtering), reflections a little stronger, lit windows and engines brighter */
function polish(root,r){const an=Math.min(16,r.capabilities.getMaxAnisotropy?.()||1)
 root.traverse(o=>{if(!o.isMesh)return
  for(const m of Array.isArray(o.material)?o.material:[o.material]){if(!m)continue
   for(const k of ['map','normalMap','roughnessMap','metalnessMap','emissiveMap','aoMap'])if(m[k]){m[k].anisotropy=an;m[k].needsUpdate=true}
   if('envMapIntensity' in m)m.envMapIntensity=1.15
   if(m.emissiveMap||(m.emissive&&m.emissive.getHex()))m.emissiveIntensity=(m.emissiveIntensity||1)*1.8
   m.needsUpdate=true}})}
/* where each wanted mount is: CCP's turret locators for this hull (from hardpoints.php), in the hull's own model space.
   The glTF conversion may have turned the axes, so each way the model could have been turned is tried, and the one that
   puts the locators on the hull's surface wins. If none does, there are no markers at all: better none than made up. */
let hpInfo={ok:false,why:''};
function place(root,spec){polish(root,R)
 root.scale.set(1,1,1);root.position.set(0,0,0);root.updateMatrixWorld(true);
 ship=new THREE.Group();const box=new THREE.Box3().setFromObject(root),sz=box.getSize(V(0,0,0)),c=box.getCenter(V(0,0,0));
 const k=L/Math.max(sz.x,sz.y,sz.z);root.scale.multiplyScalar(k);root.position.sub(c).multiplyScalar(k);ship.add(root);scene.add(ship);ship.updateMatrixWorld(true);
 const s=sz.multiplyScalar(k);
 HOME=HDIR.clone().multiplyScalar(s.length()/2/Math.sin(16*Math.PI/180)*.98);
 const meshes=[];root.traverse(o=>{if(o.isMesh){meshes.push(o);o.frustumCulled=false}});
 marks=[];hpInfo={ok:false,why:spec.hp?'':(spec.why||'')};
 const want=spec.mounts||[],hp=spec.hp;if(!hp||!want.length)return;
 const nums=Object.keys(hp).map(Number).sort((a,b)=>a-b),all=nums.flatMap(n=>hp[n]);if(!all.length){hpInfo.why='no turret mounts on this hull';return}
 // points on the hull, in ship space
 const pts=[];for(const m of meshes){const a=m.geometry&&m.geometry.attributes.position;if(!a)continue;const st=Math.max(1,Math.floor(a.count/4000));
  for(let i=0;i<a.count;i+=st)pts.push(V(0,0,0).fromBufferAttribute(a,i).applyMatrix4(m.matrixWorld))}
 if(!pts.length)return;
 const inv=new THREE.Matrix4().copy(ship.matrixWorld).invert();pts.forEach(p=>p.applyMatrix4(inv));
 // CCP's mounts are in metres; the type's radius against the model's own size gives the scale, give or take
 const rad=+spec.radius||0;if(!(rad>0)){hpInfo.why='CCP\'s data gives no size for this hull';return}
 const s0=(s.length()/2)/rad,base=new THREE.Matrix4().multiplyMatrices(inv,root.matrixWorld),rootScale=root.scale.x;
 const ors=[];for(const f of [[1,1,1],[1,1,-1],[-1,1,1],[-1,1,-1]])for(const rx of [0,Math.PI/2,-Math.PI/2])ors.push(new THREE.Matrix4().makeRotationX(rx).multiply(new THREE.Matrix4().makeScale(...f)));
 let best=null;
 for(const O of ors)for(let i=0;i<=16;i++){const sc=s0*Math.pow(1.6,(i-8)/8)/rootScale;
  const M=base.clone().multiply(new THREE.Matrix4().makeScale(sc,sc,sc)).multiply(O);
  const w=all.map(q=>V(...q).applyMatrix4(M));
  const d=w.map(p=>{let m=1e9;for(const v of pts){const e=v.distanceToSquared(p);if(e<m)m=e}return Math.sqrt(m)}).sort((x,y)=>x-y);
  const med=d[Math.floor(d.length/2)];if(!best||med<best.med)best={M,med,max:d[d.length-1],w}}
 const spread=best?new THREE.Box3().setFromPoints(best.w).getSize(V(0,0,0)).length():0;
 if(!best||best.med>L*.03||best.max>L*.1||(all.length>2&&spread<L*.08)){hpInfo.why='the model and CCP\'s mount data don\'t line up for this hull';return}
 // a slot without its own locator takes the next unused one, the way the game fills mounts in order
 const used=new Set();
 want.forEach(n=>{let q=hp[n]&&hp[n][0];if(q)used.add(n);else{const nx=nums.find(x=>!used.has(x)&&!want.includes(x));if(nx!=null){used.add(nx);q=hp[nx][0]}}
  const m=marker();if(q){m.position.copy(V(...q).applyMatrix4(best.M))}else m.visible=false;ship.add(m);marks.push(m)});
 hpInfo={ok:true,why:''}}

function load(spec,cb={}){if(!R)return;const my=++loadId;
 if(ship){scene.remove(ship);ship=null}marks=[];hi=-1;anim=null;
 let p=cache.get(spec.id);
 if(!p){const prog=e=>{if(my===loadId&&cb.onProgress)cb.onProgress(e.loaded,e.total)},get=u=>new Promise((res,rej)=>loader.load(u,res,prog,rej));
  p=get(`${document.body.dataset.assets||''}model.php?id=${spec.id}`);cache.set(spec.id,p);p.catch(()=>cache.delete(spec.id))}
 p.then(gltf=>{if(my!==loadId)return;place(gltf.scene,spec);ctl.target.set(0,0,0);cam.position.copy(HOME);ctl.update();if(cb.onDone)cb.onDone()})
  .catch(e=>{if(my===loadId&&cb.onError)cb.onError(e)})}

const ease=k=>k<.5?2*k*k:1-((2-2*k)**2)/2;
function mk(tT,tC,keep){if(!keep){auto=false;ctl.autoRotate=false}return{t0:performance.now(),d:reduce?1:750,fT:ctl.target.clone(),tT,fC:cam.position.clone(),tC}}
function focus(w){if(!ship)return;
 if(typeof w!=='number'||!marks[w]||!marks[w].visible){hi=-1;anim=mk(V(0,0,0),HOME.clone(),true);return}
 hi=w;const p=marks[w].getWorldPosition(V(0,0,0));let dir=cam.position.clone().sub(ctl.target).normalize();if(dir.y<.45){dir.y=.45;dir.normalize()}
 anim=mk(p,p.clone().addScaledVector(dir,L*.55))}
function zoom(f){const off=cam.position.clone().sub(ctl.target);const d=THREE.MathUtils.clamp(off.length()*f,ctl.minDistance,ctl.maxDistance);anim=mk(ctl.target.clone(),ctl.target.clone().add(off.setLength(d)),true)}
function loop(t){requestAnimationFrame(loop);if(!active||!R)return;
 if(anim){const k=Math.min(1,Math.max(0,(t-anim.t0)/anim.d)),e=ease(k);ctl.target.lerpVectors(anim.fT,anim.tT,e);cam.position.lerpVectors(anim.fC,anim.tC,e);if(k>=1)anim=null}
 for(let i=0;i<marks.length;i++){const u=marks[i].userData,on=i===hi,pl=on?.6+.4*Math.sin(t*.006):0;u.ring.material.opacity=on?.6+.4*pl:.3;u.sp.material.opacity=on?.5+.5*pl:.22;u.sp.scale.setScalar(L*(on?.11:.06))}
 ctl.update();R.render(scene,cam)}

function attach(el){host=el;el.prepend(R.domElement);if(ro){ro.disconnect();ro.observe(el)}size()}
/* a still of a hull on a transparent background, for page backdrops: drawn once in the site admin's browser and stored on
   the server, so ships sit in whatever scene a board picks instead of in a square of CCP's render backdrop.
   The camera stands off the hull's beam, a little ahead and above, so a long hull (a titan) is seen along its full
   length instead of end-on, with the bow toward the left: the middle of the page. Lit from the upper right */
async function bake(id,px=1400){
 const r=new THREE.WebGLRenderer({antialias:true,alpha:true,preserveDrawingBuffer:true})
 r.setPixelRatio(1);r.setSize(px,px,false);r.setClearColor(0x000000,0)
 r.outputColorSpace=THREE.SRGBColorSpace;r.toneMapping=THREE.ACESFilmicToneMapping;r.toneMappingExposure=1.18
 const sc=new THREE.Scene(),pm=new THREE.PMREMGenerator(r)
 sc.environment=pm.fromScene(new RoomEnvironment(),.04).texture;sc.environmentIntensity=.5
 const key=new THREE.DirectionalLight(0xfff2e0,2.6);key.position.set(9,9,-2);sc.add(key)
 const rim=new THREE.DirectionalLight(0x9fd0ff,2.0);rim.position.set(-8,4,-9);sc.add(rim)
 const fill=new THREE.DirectionalLight(0x8a7a9a,.45);fill.position.set(-4,-6,6);sc.add(fill)
 sc.add(new THREE.AmbientLight(0x303a46,.5))
 const gltf=await loader.loadAsync(`${document.body.dataset.assets||''}model.php?id=${id}`)
 const root=gltf.scene;polish(root,r);root.updateMatrixWorld(true)
 // hulls run along z (bow toward +z); one modelled along x is turned to match
 let sz=new THREE.Box3().setFromObject(root).getSize(V(0,0,0))
 if(sz.x>sz.z*1.2){root.rotation.y=-Math.PI/2;root.updateMatrixWorld(true)}
 const box=new THREE.Box3().setFromObject(root),c=box.getCenter(V(0,0,0));sz=box.getSize(V(0,0,0));const k=L/Math.max(sz.x,sz.y,sz.z)
 root.scale.multiplyScalar(k);root.position.sub(c).multiplyScalar(k);sc.add(root);root.updateMatrixWorld(true)
 root.traverse(o=>{if(o.isMesh)o.frustumCulled=false})
 // points on the hull, to frame it tightly from wherever the camera stands
 const pts=[];root.traverse(o=>{const a=o.isMesh&&o.geometry&&o.geometry.attributes.position;if(!a)return
  const st=Math.max(1,Math.floor(a.count/3000));for(let i=0;i<a.count;i+=st)pts.push(V(0,0,0).fromBufferAttribute(a,i).applyMatrix4(o.matrixWorld))})
 const fov=26,T=Math.tan(fov/2*Math.PI/180)*.9,cm=new THREE.PerspectiveCamera(fov,1,.02,800),dir=V(1,.34,.42).normalize()
 const look=V(0,0,0),place=d=>{cm.position.copy(look).addScaledVector(dir,d);cm.lookAt(look);cm.updateMatrixWorld(true)}
 const fit=()=>{let need=0,x0=1e9,x1=-1e9,y0=1e9,y1=-1e9;const d0=cm.position.distanceTo(look),inv=cm.matrixWorldInverse
  for(const p of pts){const q=p.clone().applyMatrix4(inv),dep=-q.z;need=Math.max(need,Math.abs(q.x)/T-dep+d0,Math.abs(q.y)/T-dep+d0)
   const sx=q.x/dep,sy=q.y/dep;x0=Math.min(x0,sx);x1=Math.max(x1,sx);y0=Math.min(y0,sy);y1=Math.max(y1,sy)}
  return{need,cx:(x0+x1)/2,cy:(y0+y1)/2}}
 place(L*4)
 for(let i=0;i<3&&pts.length;i++){const d=cm.position.distanceTo(look),f=fit()
  // move the aim point across so the hull sits in the middle of the frame, then step back just far enough to fit it
  const rt=V(1,0,0).applyQuaternion(cm.quaternion),up=V(0,1,0).applyQuaternion(cm.quaternion)
  look.addScaledVector(rt,f.cx*d).addScaledVector(up,f.cy*d);place(d);place(Math.max(L*.6,fit().need))}
 if(!pts.length){const sph=new THREE.Box3().setFromObject(root).getBoundingSphere(new THREE.Sphere());place(sph.radius/Math.sin(13*Math.PI/180))}
 r.render(sc,cm)
 const url=r.domElement.toDataURL('image/png')
 pm.dispose();r.dispose();r.forceContextLoss?.()
 return url}
window.SV={ok:true,init,attach,load,focus,zoom,bake,hp:()=>hpInfo,setActive:b=>{active=b},getAuto:()=>auto,setAuto:b=>{auto=b;if(ctl)ctl.autoRotate=b}};
window.dispatchEvent(new Event('sv-ready'));
