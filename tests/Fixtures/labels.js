const out = [];
outer: for (let i = 0; i < 4; i++) {
  for (let j = 0; j < 4; j++) {
    if (j === 2) continue outer;
    if (i === 3) break outer;
    out.push(`${i}${j}`);
  }
}
let n = 0;
loop: while (true) {
  n++;
  do {
    if (n < 3) continue loop;
    break loop;
  } while (false);
}
out.push(n);
block: {
  out.push('in');
  if (n === 3) break block;
  out.push('never');
}
a: b: for (const x of [1, 2, 3]) {
  for (const y of [1, 2]) {
    if (x === 2) continue a;
    if (x === 3) break b;
    out.push(x * 10 + y);
  }
}
const k = { p: 1, q: 2, r: 3 };
keys: for (const key in k) {
  switch (key) {
    case 'q': continue keys;
    case 'r': break keys;
  }
  out.push(key);
}
sw: switch (1) {
  case 1:
    for (;;) { break sw; }
    out.push('never');
}
function f() {
  inner: for (let i = 0; ; i++) {
    try {
      if (i === 2) break inner;
    } finally {
      out.push('f' + i);
    }
  }
  return 'done';
}
out.push(f());
lbl: if (n) { out.push('if'); break lbl; }
let m = 0;
d: do { m++; if (m < 5) continue d; } while (m < 3);
out.push(m);
async function g() {
  const r = [];
  o: for (const v of [1, 2, 3]) {
    await null;
    for (const w of [1, 2]) { if (v === 2) continue o; r.push(v * w); }
  }
  return r;
}
out.push(await g());
return out;
