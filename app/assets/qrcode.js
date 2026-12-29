/**
 * app/assets/qrcode.js
 * Self-contained ISO/IEC 18004 QR Code SVG generator (Versions 1..10, Level L, up to 271 UTF-8 bytes).
 * Supports proper multi-block Reed-Solomon interleaving & version info bits (zero external CDN).
 */
(function (global) {
  var EXP = new Array(256), LOG = new Array(256);
  for (var i = 0; i < 8; i++) EXP[i] = 1 << i;
  for (var i = 8; i < 256; i++) EXP[i] = EXP[i - 4] ^ EXP[i - 5] ^ EXP[i - 6] ^ EXP[i - 8];
  for (var i = 0; i < 255; i++) LOG[EXP[i]] = i;

  function gmul(a, b) { return (a === 0 || b === 0) ? 0 : EXP[(LOG[a] + LOG[b]) % 255]; }

  function rsPoly(deg) {
    var p = [1];
    for (var i = 0; i < deg; i++) {
      var q = new Array(p.length + 1).fill(0);
      for (var j = 0; j < p.length; j++) {
        q[j] ^= p[j];
        q[j + 1] ^= gmul(p[j], EXP[i]);
      }
      p = q;
    }
    return p;
  }

  function rsEncode(data, ecLen) {
    var gen = rsPoly(ecLen);
    var msg = data.concat(new Array(ecLen).fill(0));
    for (var i = 0; i < data.length; i++) {
      var coef = msg[i];
      if (coef !== 0) {
        for (var j = 0; j < gen.length; j++) {
          msg[i + j] ^= gmul(gen[j], coef);
        }
      }
    }
    return msg.slice(data.length);
  }

  // ISO 18004 Level-L version specs (v 1..10): blocks = [[count, dataPerBlock, ecPerBlock], ...]
  var VER_TABLE = [
    null,
    { v: 1,  cap: 19,  blocks: [[1, 19, 7]],              align: [] },
    { v: 2,  cap: 34,  blocks: [[1, 34, 10]],             align: [6, 18] },
    { v: 3,  cap: 55,  blocks: [[1, 55, 15]],             align: [6, 22] },
    { v: 4,  cap: 80,  blocks: [[1, 80, 20]],             align: [6, 26] },
    { v: 5,  cap: 108, blocks: [[1, 108, 26]],            align: [6, 30] },
    { v: 6,  cap: 136, blocks: [[2, 68, 18]],             align: [6, 34] },
    { v: 7,  cap: 156, blocks: [[2, 78, 20]],             align: [6, 22, 38], vbits: 0x07C94 },
    { v: 8,  cap: 194, blocks: [[2, 97, 24]],             align: [6, 24, 42], vbits: 0x085BC },
    { v: 9,  cap: 232, blocks: [[2, 116, 30]],            align: [6, 26, 46], vbits: 0x09A99 },
    { v: 10, cap: 274, blocks: [[2, 68, 18], [2, 69, 18]], align: [6, 28, 50], vbits: 0x0A4D3 },
  ];

  function createQr(str) {
    var bytes = [];
    for (var i = 0; i < str.length; i++) {
      var ch = str.charCodeAt(i);
      if (ch < 0x80) bytes.push(ch);
      else if (ch < 0x800) { bytes.push(0xc0 | (ch >> 6), 0x80 | (ch & 0x3f)); }
      else { bytes.push(0xe0 | (ch >> 12), 0x80 | ((ch >> 6) & 0x3f), 0x80 | (ch & 0x3f)); }
    }
    var spec = null;
    for (var v = 1; v < VER_TABLE.length; v++) {
      var hdrBytes = v >= 10 ? 3 : 2;
      if (bytes.length + hdrBytes <= VER_TABLE[v].cap) { spec = VER_TABLE[v]; break; }
    }
    if (!spec) {
      spec = VER_TABLE[10];
      bytes = bytes.slice(0, spec.cap - 3);
    }

    var bits = [];
    function pushBits(val, len) { for (var b = len - 1; b >= 0; b--) bits.push((val >> b) & 1); }
    pushBits(4, 4); // byte mode
    pushBits(bytes.length, spec.v >= 10 ? 16 : 8);
    for (var i = 0; i < bytes.length; i++) pushBits(bytes[i], 8);
    var maxBits = spec.cap * 8;
    for (var t = 0; t < 4 && bits.length < maxBits; t++) bits.push(0);
    while (bits.length % 8 !== 0) bits.push(0);

    var data = [];
    for (var i = 0; i < bits.length; i += 8) {
      var val = 0;
      for (var j = 0; j < 8; j++) val = (val << 1) | bits[i + j];
      data.push(val);
    }
    var pads = [0xec, 0x11], pi = 0;
    while (data.length < spec.cap) data.push(pads[pi++ % 2]);

    // Split into RS blocks & interleave per ISO 18004
    var dBlocks = [], eBlocks = [], pos = 0, maxD = 0, maxE = 0;
    for (var g = 0; g < spec.blocks.length; g++) {
      var cnt = spec.blocks[g][0], dLen = spec.blocks[g][1], eLen = spec.blocks[g][2];
      for (var k = 0; k < cnt; k++) {
        var blk = data.slice(pos, pos + dLen);
        pos += dLen;
        dBlocks.push(blk);
        eBlocks.push(rsEncode(blk, eLen));
        if (dLen > maxD) maxD = dLen;
        if (eLen > maxE) maxE = eLen;
      }
    }
    var codewords = [];
    for (var c = 0; c < maxD; c++) {
      for (var b = 0; b < dBlocks.length; b++) {
        if (c < dBlocks[b].length) codewords.push(dBlocks[b][c]);
      }
    }
    for (var c = 0; c < maxE; c++) {
      for (var b = 0; b < eBlocks.length; b++) {
        if (c < eBlocks[b].length) codewords.push(eBlocks[b][c]);
      }
    }

    var n = 17 + spec.v * 4;
    var cells = Array.from({ length: n }, function () { return new Array(n).fill(false); });
    var fixed = Array.from({ length: n }, function () { return new Array(n).fill(false); });

    function setMod(r, c, v) { cells[r][c] = !!v; fixed[r][c] = true; }
    function finder(r0, c0) {
      for (var r = -1; r <= 7; r++) {
        for (var c = -1; c <= 7; c++) {
          var rr = r0 + r, cc = c0 + c;
          if (rr < 0 || rr >= n || cc < 0 || cc >= n) continue;
          var on = (r >= 0 && r <= 6 && c >= 0 && c <= 6) &&
            (r === 0 || r === 6 || c === 0 || c === 6 || (r >= 2 && r <= 4 && c >= 2 && c <= 4));
          setMod(rr, cc, on);
        }
      }
    }
    finder(0, 0); finder(0, n - 7); finder(n - 7, 0);
    for (var i = 8; i < n - 8; i++) { setMod(6, i, i % 2 === 0); setMod(i, 6, i % 2 === 0); }
    for (var ai = 0; ai < spec.align.length; ai++) {
      for (var aj = 0; aj < spec.align.length; aj++) {
        var ar = spec.align[ai], ac = spec.align[aj];
        if (fixed[ar][ac]) continue;
        for (var r = -2; r <= 2; r++) {
          for (var c = -2; c <= 2; c++) {
            setMod(ar + r, ac + c, Math.max(Math.abs(r), Math.abs(c)) !== 1);
          }
        }
      }
    }
    setMod(4 * spec.v + 9, 8, true);

    // Reserve format info areas
    for (var i = 0; i < 9; i++) {
      if (!fixed[8][i]) setMod(8, i, false);
      if (!fixed[i][8]) setMod(i, 8, false);
    }
    for (var i = 0; i < 8; i++) {
      setMod(8, n - 1 - i, false);
      setMod(n - 1 - i, 8, false);
    }

    // Write version info bits for v >= 7
    if (spec.vbits) {
      for (var i = 0; i < 18; i++) {
        var bit = ((spec.vbits >> i) & 1) === 1;
        var r = Math.floor(i / 3), c = n - 11 + (i % 3);
        setMod(r, c, bit);
        setMod(c, r, bit);
      }
    }

    // Place data + EC bits using mask 0 ((r + c) % 2 === 0)
    var allBits = [];
    for (var i = 0; i < codewords.length; i++) {
      for (var b = 7; b >= 0; b--) allBits.push((codewords[i] >> b) & 1);
    }
    var bi = 0, up = true;
    for (var col = n - 1; col > 0; col -= 2) {
      if (col === 6) col--;
      for (var step = 0; step < n; step++) {
        var row = up ? n - 1 - step : step;
        for (var off = 0; off < 2; off++) {
          var cc = col - off;
          if (!fixed[row][cc]) {
            var bit = bi < allBits.length ? allBits[bi++] : 0;
            if ((row + cc) % 2 === 0) bit ^= 1;
            cells[row][cc] = bit === 1;
          }
        }
      }
      up = !up;
    }

    // Format info: Level L (01) + Mask 0 (000) -> 0x77C4
    var fmt = 0x77C4;
    for (var i = 0; i < 15; i++) {
      var m = ((fmt >> i) & 1) === 1;
      if (i < 6) cells[i][8] = m;
      else if (i < 8) cells[i + 1][8] = m;
      else cells[n - 15 + i][8] = m;
      if (i < 8) cells[8][n - i - 1] = m;
      else if (i < 9) cells[8][15 - i - 1 + 1] = m;
      else cells[8][15 - i - 1] = m;
    }
    return { size: n, cells: cells };
  }

  function buildSimpleSvg(text, size) {
    var qr = createQr(text || '');
    var n = qr.size;
    var quiet = 4;
    var total = n + quiet * 2;
    var d = [];
    for (var r = 0; r < n; r++) {
      for (var c = 0; c < n; c++) {
        if (qr.cells[r][c]) {
          d.push('M' + (c + quiet) + ',' + (r + quiet) + 'h1v1h-1z');
        }
      }
    }
    return '<svg xmlns="http://www.w3.org/2000/svg" width="' + size + '" height="' + size + '" viewBox="0 0 ' + total + ' ' + total + '" shape-rendering="crispEdges">'
      + '<rect width="' + total + '" height="' + total + '" fill="#ffffff" rx="2"/>'
      + '<path d="' + d.join('') + '" fill="#111827"/></svg>';
  }

  global.RoyalQR = { svg: buildSimpleSvg };
})(window);
