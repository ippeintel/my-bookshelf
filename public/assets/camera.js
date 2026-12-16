'use strict';
// カメラで本のバーコード（ISBN）を読む。映像は端末の中だけで処理し、どこにも送らない。
// iPhone の Safari には標準の読み取り機能がないため、どの端末でも zxing-wasm を使う
let barcodeReader = null;

/**
 * video に映像を出してISBNを読む。読めたら onRead(isbn) を呼ぶ。
 * continuous なら止まらずに読み続ける（写り続けている同じ本は1回だけ）。say(文, エラーか) で状態を知らせる
 */
function createScanner({ video, light, say }) {
  const canvas = document.createElement('canvas');
  let stream = null, session = 0;

  function loadReader() {
    return barcodeReader ??= (async () => {
      await new Promise((resolve, reject) => document.head.append(
        Object.assign(document.createElement('script'), { src: 'assets/zxing/reader.js', onload: resolve, onerror: reject })));
      const res = await fetch('assets/zxing/zxing_reader.wasm');
      if (!res.ok) throw new Error();
      const wasmBinary = await res.arrayBuffer();
      await ZXingWASM.prepareZXingModule({ overrides: { wasmBinary }, fireImmediately: true });
    })().catch(() => {
      barcodeReader = null;   // 通信の失敗なら、次に開いたときにやり直す
      throw new Error('読み取りの準備ができませんでした。通信状態を確認して、開き直してください。');
    });
  }

  const CAMERA_ERRORS = {
    NotAllowedError: 'カメラの使用が許可されていません。ブラウザの設定で、このサイトのカメラを許可してください。',
    NotFoundError: 'カメラが見つかりません。',
    NotReadableError: 'カメラを使えません。ほかのアプリがカメラを使っていないか確認してください。',
  };

  // 近くの小さなバーコードを離れたまま大きく写せるよう、できる端末では2倍に拡大する
  async function tuneCamera(track) {
    const can = track.getCapabilities?.() ?? {};
    const set = {};
    if (can.focusMode?.includes('continuous')) set.focusMode = 'continuous';
    if (can.zoom?.max >= 2) set.zoom = Math.max(2, can.zoom.min);
    if (Object.keys(set).length) await track.applyConstraints({ advanced: [set] }).catch(() => null);
    light.hidden = !can.torch;
    light.setAttribute('aria-pressed', 'false');
  }

  async function start(onRead, { continuous = false } = {}) {
    stop();
    const mine = session;
    say('カメラを準備しています…');
    light.hidden = true;
    try {
      if (!navigator.mediaDevices?.getUserMedia) throw new Error('このブラウザではカメラを使えません。ISBNを入力して探してください。');
      const ready = loadReader();
      ready.catch(() => null);
      const s = await navigator.mediaDevices.getUserMedia({
        audio: false,
        video: { facingMode: { ideal: 'environment' }, width: { ideal: 1920 }, height: { ideal: 1080 } },
      });
      // 許可を待つ間に閉じられていたら、カメラを止めて終わる
      if (mine !== session) { s.getTracks().forEach(t => t.stop()); return; }
      stream = s;
      const track = s.getVideoTracks()[0];
      track.addEventListener('ended', () => { if (mine === session) say('カメラが止まりました。開き直してください。', true); });
      video.srcObject = s;
      await video.play();
      await tuneCamera(track);
      await ready;
      if (mine !== session) return;
      say('978で始まるバーコードを枠に入れてください。近すぎるとぼやけるので、25cmほど離してください。');
      scan(mine, onRead, continuous);
    } catch (e) {
      if (mine !== session) return;
      stop();
      say(CAMERA_ERRORS[e.name] ?? (e instanceof DOMException ? 'カメラを開始できませんでした。' : e.message), true);
    }
  }

  async function scan(mine, onRead, continuous) {
    let last = '', held = '', heldAt = 0;
    while (mine === session) {
      let found = '';
      if (video.videoWidth) {
        try {
          found = await readFrame();
        } catch (e) {
          console.error(e);
          if (mine === session) { stop(); say('読み取り中に問題が起きました。開き直してください。', true); }
          return;
        }
      }
      if (mine !== session) return;
      // 読み間違いを避けるため、続けて2回同じ番号が読めたら確定する
      if (found && found === last && found !== held) {
        held = found;
        navigator.vibrate?.(80);
        onRead(found);
        if (!continuous) return;
      }
      if (found && found === held) heldAt = Date.now();
      else if (Date.now() - heldAt > 1500) held = '';   // いったん外せば、同じ本をもう一度読める
      last = found || last;
      await new Promise(resolve => setTimeout(resolve, 80));
    }
  }

  async function readFrame() {
    // 画面に見えている範囲（映像の中央）だけを調べる
    const box = video.getBoundingClientRect();
    const scale = Math.max(box.width / video.videoWidth, box.height / video.videoHeight);
    const w = box.width / scale, h = box.height / scale;
    const shrink = Math.min(1, 1920 / Math.max(w, h));   // 離して写した小さなバーコードも読めるよう、細かさを残す
    canvas.width = Math.round(w * shrink);
    canvas.height = Math.round(h * shrink);
    const ctx = canvas.getContext('2d', { willReadFrequently: true });
    ctx.drawImage(video, (video.videoWidth - w) / 2, (video.videoHeight - h) / 2, w, h, 0, 0, canvas.width, canvas.height);
    const results = await ZXingWASM.readBarcodes(ctx.getImageData(0, 0, canvas.width, canvas.height),
      { formats: ['EAN13'], tryHarder: true, maxNumberOfSymbols: 4 });
    // 日本の本にはバーコードが2つある。下の段（192…）は価格と分類なので使わない
    return results.find(r => r.isValid && /^97[89]\d{10}$/.test(r.text))?.text ?? '';
  }

  function stop() {
    session++;
    stream?.getTracks().forEach(t => t.stop());
    stream = null;
    video.srcObject = null;
  }

  light.addEventListener('click', async () => {
    const on = light.getAttribute('aria-pressed') !== 'true';
    await stream?.getVideoTracks()[0].applyConstraints({ advanced: [{ torch: on }] }).catch(() => null);
    light.setAttribute('aria-pressed', String(on));
  });

  return { start, stop, isRunning: () => stream !== null };
}

// ---- 画面を見ていなくても結果が分かるように音を鳴らす（成功は高い音1回、確認が必要なら低い音2回） ----
let soundContext = null;
/** 音は、ボタンを押したときに準備しないと鳴らせない（iPhone）。画面を開くボタンの処理で呼ぶ */
function prepareSound() {
  try { soundContext ??= new AudioContext(); soundContext.resume(); } catch { soundContext = null; }
}
function beep(ok) {
  if (!soundContext) return;
  for (const [at, hz] of ok ? [[0, 1200]] : [[0, 320], [.18, 320]]) {
    const o = soundContext.createOscillator(), g = soundContext.createGain();
    o.frequency.value = hz;
    g.gain.value = .15;
    o.connect(g).connect(soundContext.destination);
    o.start(soundContext.currentTime + at);
    o.stop(soundContext.currentTime + at + .12);
  }
}

// ---- 1冊だけ読み取って閉じる画面（本の登録用） ----
const camera = (() => {
  const dialog = $('camera'), message = $('camera-message');
  const scanner = createScanner({
    video: $('camera-video'),
    light: $('camera-light'),
    say(text, isError = false) {
      message.textContent = text;
      message.classList.toggle('error', isError);
    },
  });

  function open(callback) {
    if (dialog.open) return;
    dialog.showModal();
    scanner.start(isbn => { close(); callback(isbn); });
  }
  // カメラを先に止めてから閉じる。Escで閉じたときは close イベントで止める
  function close() {
    scanner.stop();
    dialog.close();
  }
  dialog.addEventListener('close', () => { if (!dialog.open) scanner.stop(); });
  $('camera-close').addEventListener('click', close);
  // 別のアプリに切り替えたら、カメラをつけたままにしない
  document.addEventListener('visibilitychange', () => { if (document.hidden && scanner.isRunning()) close(); });

  return { open, close, isOpen: () => dialog.open };
})();
