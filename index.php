<?php
/* ========================== CONFIG ========================== */
$FEEDS = [
  // Add any feeds you want (RSS or Atom)
  "السومرية — آخر الأخبار" => "https://www.alsumaria.tv/Rss/iraq-latest-news/ar",
  "السومرية — محليات"     => "https://www.alsumaria.tv/Rss/News/ar/48/%D9%85%D8%AD%D9%84%D9%8A%D8%A7%D8%AA",
   "سكاي نيوز عربية"        => "https://www.skynewsarabia.com/rss.xml",
   "BBC عربي"               => "https://feeds.bbci.co.uk/arabic/rss.xml",
];

$ITEMS_PER_SOURCE = isset($_GET["items"]) ? intval($_GET["items"]) : 12;     // cap per source (keeps it snappy)

$CACHE_TTL_SEC     = 300;   // fetch cache (5 min)
$AUTO_REFRESH_SEC  = 300;   // page auto-reload (5 min)

$CARDS_PER_PAGE = (isset($_SERVER['HTTP_USER_AGENT']) && strpos($_SERVER['HTTP_USER_AGENT'],'Portrait')!==false)
  ? 6  // portrait preset via kiosk UA
  : 12; // landscape

if (isset($_GET["cards"]))
    $CARDS_PER_PAGE = intval($_GET["cards"]);

$ROTATE_MS         = isset($_GET["time"]) ? intval($_GET["time"]) * 1000 : 20000; // rotate every 20s
$CACHE_DIR         = __DIR__ . "/cache";
/* ============================================================ */

if (!is_dir($CACHE_DIR)) @mkdir($CACHE_DIR, 0777, true);

function cached_get(string $url, int $ttl, string $dir): ?string {
  $key = $dir . "/" . md5($url) . ".cache";
  if (is_file($key) && (time() - filemtime($key) < $ttl)) {
    $d = @file_get_contents($key);
    if ($d !== false && strlen(trim($d))>0) return $d;
  }
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_USERAGENT      => "ScreenBoard/1.0 (+PHP)",
    CURLOPT_TIMEOUT        => 12,
    CURLOPT_ENCODING       => "",  // auto gzip/deflate
    CURLOPT_SSL_VERIFYPEER => true,
  ]);
  $d = curl_exec($ch);
  $ok = $d !== false && curl_errno($ch)===0;
  $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  curl_close($ch);
  if ($ok && $code < 400 && strlen(trim((string)$d))>0) { @file_put_contents($key, $d); return $d; }
  if (is_file($key)) { $d=@file_get_contents($key); if ($d!==false && strlen(trim($d))>0) return $d; }
  return null;
}

function absolute_url(string $href, string $base): string {
  if ($href === '') return $base;
  if (preg_match('~^https?://~i', $href)) return $href;
  if ($href[0] === '?') return rtrim($base,'/').'/?'.ltrim($href,'?');
  if ($href[0] === '/') return rtrim($base,'/').$href;
  return rtrim($base,'/').'/'.$href;
}

function item_image(SimpleXMLElement $item): ?string {
  $media = $item->children('http://search.yahoo.com/mrss/');
  if (isset($media->thumbnail['url'])) return (string)$media->thumbnail['url'];
  if (isset($media->content['url']))   return (string)$media->content['url'];
  if (isset($item->enclosure['url']))  return (string)$item->enclosure['url'];
  $content = $item->children('http://purl.org/rss/1.0/modules/content/');
  $raw = (string)($content->encoded ?? $item->description ?? '');
  if ($raw && preg_match('/<img[^>]+src=["\']([^"\']+)["\']/i',$raw,$m)) return $m[1];
  return null;
}

function parse_feed($display, $xml, $limit = 20) {
  $out = [];

//print_r($xml);

  if (!$xml instanceof SimpleXMLElement)
    $xml = simplexml_load_string($xml);


  if (!$xml) return $out;

  // Handle RSS channel
  if (isset($xml->channel)) {
    $count = 0;
    foreach ($xml->channel->item as $item) {
      if ($count++ >= $limit) break;

      $title = trim((string)$item->title);
      $link  = trim((string)$item->link);
      $desc  = trim(strip_tags((string)$item->description));
      $date  = strtotime((string)$item->pubDate) ?: time();

      // --- FIX HERE: get media namespace children ---
        // get MRSS namespace children
        $media = $item->children('http://search.yahoo.com/mrss/');
        
        $img = null;
        
        // <media:content url="..."> (may appear multiple times)
        if (isset($media->content)) {
          foreach ($media->content as $mc) {
            $attrs = $mc->attributes();              // <-- attributes live here
            if (isset($attrs['url'])) {
              $img = (string)$attrs['url'];
              break;
            }
          }
        }
        
        // fallback: <media:thumbnail url="...">
        if (!$img && isset($media->thumbnail)) {
          foreach ($media->thumbnail as $mt) {
            $attrs = $mt->attributes();
            if (isset($attrs['url'])) {
              $img = (string)$attrs['url'];
              break;
            }
          }
        }
        
        // some feeds nest <media:group><media:content .../></media:group>
        if (!$img && isset($media->group->content)) {
          foreach ($media->group->content as $mc) {
            $attrs = $mc->attributes();
            if (isset($attrs['url'])) {
              $img = (string)$attrs['url'];
              break;
            }
          }
        }
        
        // last fallback: <enclosure url="...">
        if (!$img && isset($item->enclosure['url'])) {
          $img = (string)$item->enclosure['url'];
        }


      $out[] = [
        'feedTitle' => $display,
        'title' => $title,
        'link'  => $link,
        'desc'  => $desc,
        'date'  => $date,
        'img'   => $img,
      ];
    }
  }

  return $out;
}


function time_ago(int $ts): string {
  $d=max(1,time()-$ts); $u=[31536000=>"سنة",2592000=>"شهر",604800=>"أسبوع",86400=>"يوم",3600=>"ساعة",60=>"دقيقة",1=>"ثانية"];
  foreach($u as $s=>$n){ if($d>=$s){ $v=floor($d/$s); return $v." ".$n." مضت"; } } return "الآن";
}

/* collect + sort by source name (locale aware if intl) then newest */
$all=[];
foreach($FEEDS as $name=>$url){
  $xml=cached_get($url,$CACHE_TTL_SEC,$CACHE_DIR);

  $items=parse_feed($name,$xml??'', $ITEMS_PER_SOURCE);

  $all=array_merge($all,$items);
}
if(class_exists('Collator')){ $c=new Collator('ar'); usort($all,function($a,$b)use($c){ $x=$c->compare($a['feedTitle'],$b['feedTitle']); return $x===0?($b['date']<=>$a['date']):$x;}); }
else { usort($all,function($a,$b){ $x=strcmp($a['feedTitle'],$b['feedTitle']); return $x===0?($b['date']<=>$a['date']):$x;}); }

/* chunk for rotation */
$pages = array_chunk($all, max(1,$CARDS_PER_PAGE));
?>
<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<meta http-equiv="refresh" content="<?= (int)$AUTO_REFRESH_SEC ?>"> <!-- auto reload -->
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">

<title>لوحة الأخبار</title>
<style>
/* ====== Root + Reset ====== */
:root{
  --bg:#0b0f14;
  --card:#131a22;
  --card-hover:#18212b;
  --text:#e6edf3;
  --muted:#9fb0c0;
  --ring:#233142;
  --radius:18px;
  --gap:14px;
  --shadow: 0 8px 22px rgba(0,0,0,.35);
}

*{ box-sizing:border-box; }

html, body{
  height:100%;
  margin:0;
  background:var(--bg);
  color:var(--text);
  font-family: system-ui, "Tajawal","Cairo","Noto Naskh Arabic", Arial, sans-serif;
  direction: rtl;
}

/* ====== Layout Wrappers ====== */
.wrap{
  max-width: 1800px;
  margin: 20px auto;
  padding: 0 20px;
}

header{
  display:flex;
  justify-content:space-between;
  align-items:center;
  margin-bottom:12px;
}

header h1{
  margin:0;
  font-size:18px;
  font-weight:800;
  letter-spacing:.2px;
}

header .note{
  color:var(--muted);
  font-size:14px;
}

/* ====== Grid ====== */
.grid{
  display:grid;
  grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
  gap: var(--gap);
}

/* ====== Card (portrait-first: vertical) ====== */
.card{
  display:flex;
  flex-direction: column;           /* portrait default */
  background: var(--card);
  color: var(--text);
  border: 1px solid var(--ring);
  border-radius: var(--radius);
  overflow: hidden;
  min-height: 280px;
  box-shadow: var(--shadow);
  transition: background .18s ease, transform .18s ease;
}

/* optional hover effect (won’t show on signage but harmless) */
.card:hover{ background: var(--card-hover); transform: translateY(-2px); }

/* Image on top in portrait */
.thumb{
  position: relative;
  width: 100%;
  padding-top: 56%;                 /* 16:9 placeholder height */
  background: #0e141b;
  overflow: hidden;
  border-radius: 0;                  /* consistent edges */
}
.thumb img{
  position:absolute; inset:0;
  width:100%; height:100%;
  object-fit: cover;
  filter: saturate(1.05) contrast(1.02);
}

/* Content */
.body{
  padding: 14px;
  display: flex;
  flex-direction: column;
}

.title{
  margin: 0 0 8px 0;
  line-height: 1.4;
  font-weight: 800;
  font-size: clamp(18px, 2.6vw, 26px);
  display: -webkit-box;
  -webkit-line-clamp: 3;
  -webkit-box-orient: vertical;
  overflow: hidden;
}

.desc{
  margin: 0 0 10px 0;
  font-size: clamp(13px, 1.8vw, 16px);
  line-height: 1.6;
  color: var(--muted);
  display: -webkit-box;
  -webkit-line-clamp: 3;
  -webkit-box-orient: vertical;
  overflow: hidden;
}

.meta{
  margin-top: auto;
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 10px;
  color: var(--muted);
  font-size: clamp(12px, 1.6vw, 14px);
}

.badge{
  padding: 4px 10px;
  border: 1px solid var(--ring);
  border-radius: 999px;
  white-space: nowrap;
  max-width: 65%;
  overflow: hidden;
  text-overflow: ellipsis;
}

/* ====== Landscape: horizontal card layout ====== */
@media (orientation: landscape){

  .grid{
    grid-template-columns: repeat(auto-fill, minmax(420px, 1fr));
    gap: var(--gap);
  }

  .card{
    flex-direction: row;            /* flip to row */
    min-height: 230px;
  }

  .thumb{
    flex: 0 0 44%;
    padding-top: 0;                 /* remove portrait hack */
    height: auto;
    aspect-ratio: 16 / 9;           /* modern browsers */
    border-radius: 12px;
    overflow: hidden;
  }

  .thumb img{
    position:absolute; inset:0;
    width:100%; height:100%;
    object-fit: cover;
  }

  .body{
    padding: 12px 14px;
  }

  .title{
    font-size: clamp(16px, 1.6vw, 22px);
    -webkit-line-clamp: 3;
  }

  .desc{
    font-size: clamp(12px, 1.2vw, 15px);
    -webkit-line-clamp: 2;
  }

  .meta{
    font-size: clamp(11px, 1.1vw, 13px);
  }
}

/* ====== Very small devices: 1 column portrait ====== */
@media (max-width: 480px) and (orientation: portrait){
  .grid{ grid-template-columns: 1fr; }
}

/* ====== Ultra-wide signage panels ====== */
@media (min-aspect-ratio: 21/9){
  .grid{ grid-template-columns: repeat(auto-fill, minmax(500px, 1fr)); }
  .thumb{ flex-basis: 40%; }
}

/* ====== Page rotation helpers (if you paginate in PHP) ====== */
.page{ display: none; }
.page.active{ display: block; animation: fade .5s ease; }

@keyframes fade{ from{opacity:0} to{opacity:1} }

/* ====== Optional: signage feel (no pointer) ====== */
/* body { cursor: none; } */











/* ===== Weather widget ===== */
.weather{
  background:#101621;
  border:1px solid var(--ring);
  border-radius:18px;
  padding:12px 14px;
  margin-bottom:14px;
}
.wx-head{display:flex;align-items:baseline;gap:10px;margin-bottom:8px}
.wx-title{font-weight:900;font-size:clamp(18px,1.6vw,22px)}
.wx-sub{color:var(--muted);font-size:clamp(12px,1vw,14px)}

/* Fills screen width evenly */
.wx-bar{
  display:grid;
  grid-template-columns: repeat(auto-fit, minmax(0, 1fr));
  gap:10px;
  width:100%;
}
.wx-day{
  background:#0f1620;
  border:1px solid var(--ring);
  border-radius:14px;
  padding:10px;
  display:flex;
  flex-direction:column;
  gap:8px;
  min-height:120px;
}

.wx-row{display:flex;align-items:center;justify-content:space-between;gap:8px}
.wx-icon{font-size:22px}
.wx-name{font-weight:800}
.wx-date{color:var(--muted);font-size:12px}

.wx-tempbar{position:relative;height:10px;background:#0c121a;border-radius:999px;overflow:hidden;border:1px solid #1c2633}
.wx-tempbar>.range{position:absolute;top:0;bottom:0;border-radius:999px;background:linear-gradient(90deg,#2aa6ff,#ff8a00)}

.wx-rainbar{position:relative;height:5px;background:#0c121a;border-radius:999px;overflow:hidden;border:1px solid #1c2633;margin-top:4px}
.wx-rainbar>.rain{position:absolute;top:0;bottom:0;border-radius:999px;background:#3aa1ff66}

.wx-temps{display:flex;justify-content:space-between;font-size:13px}
.wx-temps .tmax{font-weight:700}
.wx-temps .tmin{color:var(--muted)}

.wx-legend{color:var(--muted);font-size:12px;margin-top:6px;display:flex;gap:14px;align-items:center}
.dot{display:inline-block;width:10px;height:10px;border-radius:999px;margin-inline-start:6px;transform:translateY(1px)}
.dot-hot{background:#ff8a00}
.dot-cool{background:#2aa6ff}
.dot-rain{background:#3aa1ff66;outline:1px solid #1c2633}

/* Portrait: slightly taller blocks */
@media (orientation:portrait){
  .wx-day{min-height:140px}
}


</style>
</head>
<body>
<!-- Audio Section -->
<audio id="player" autoplay></audio>


<!-- ===== Weather (Baghdad) ===== -->
<section class="weather">
  <div class="wx-head">
    <div class="wx-title">طقس بغداد</div>
    <div class="wx-sub" id="wx-updated">—</div>
  </div>

  <!-- Horizontal bar with day segments -->
  <div class="wx-bar" id="wx-bar" aria-label="توقعات الأيام القادمة"></div>

  <!-- Small legend -->
  <div class="wx-legend">
    <span class="dot dot-hot"></span> أعلى حرارة
    <span class="dot dot-cool"></span> أدنى حرارة
    <span class="dot dot-rain"></span> احتمال/كمية أمطار
  </div>
</section>

<script>
   
  const playlist = [
    "audio1.mp3",
    "audio2.mp3",
    "audio3.mp3",
    "audio4.mp3",
    "audio5.mp3",
    "audio6.mp3",
    "audio7.mp3",
    "audio8.mp3",
    "audio9.mp3",
  ];

  let index = 0;
  const player = document.getElementById("player");

  
  player.src = playlist[index];
  player.play();

  
  player.addEventListener("ended", () => {
    index++; 

   
    if (index >= playlist.length) {
      index = 0;
    }

   
    player.src = playlist[index];
    player.play();
  });
  
(() => {
  const elBar = document.getElementById('wx-bar');
  const elUpd = document.getElementById('wx-updated');
  if (!elBar) return;

  const url = new URL('https://api.open-meteo.com/v1/forecast');
  url.search = new URLSearchParams({
    latitude: 33.3152, longitude: 44.3661, timezone: 'Asia/Baghdad',
    daily: 'temperature_2m_max,temperature_2m_min,precipitation_probability_max,precipitation_sum,weathercode',
    current_weather: true
  });

  const wxIcon = (c)=>(
    [0].includes(c)?'☀️':[1,2].includes(c)?'🌤️':[3].includes(c)?'☁️':[45,48].includes(c)?'🌫️':
    [51,53,55,56,57].includes(c)?'🌦️':[61,63,65,66,67,80,81,82].includes(c)?'🌧️':
    [71,73,75,77,85,86].includes(c)?'❄️':[95,96,99].includes(c)?'⛈️':'🌡️');
  const dName=(i)=>new Date(i+'T12:00:00').toLocaleDateString('ar-IQ',{weekday:'short'});
  const dDate=(i)=>new Date(i+'T12:00:00').toLocaleDateString('ar-IQ',{month:'numeric',day:'numeric'});

  fetch(url).then(r=>r.json()).then(data=>{
    const d=data.daily, len=Math.min(d.time.length,7); // show up to 7 days
    const mins=d.temperature_2m_min, maxs=d.temperature_2m_max;
    const gmin=Math.min(...mins), gmax=Math.max(...maxs), span=Math.max(1,gmax-gmin);
    const prob=d.precipitation_probability_max||[], rain=d.precipitation_sum||[];
    elUpd.textContent='آخر تحديث: '+new Date().toLocaleString('ar-IQ',{hour12:false,timeZone:'Asia/Baghdad'});
    elBar.innerHTML='';
    for(let i=0;i<len;i++){
      const tmin=Math.round(mins[i]),tmax=Math.round(maxs[i]),wxc=d.weathercode[i];
      const p=prob[i]||0,rs=rain[i]||0;
      const left=((tmin-gmin)/span)*100,width=Math.max(2,((tmax-tmin)/span)*100);
      elBar.innerHTML+=`
      <div class="wx-day">
        <div class="wx-row"><div class="wx-name">${dName(d.time[i])}</div><div class="wx-icon">${wxIcon(wxc)}</div></div>
        <div class="wx-date">${dDate(d.time[i])}</div>
        <div class="wx-tempbar"><div class="range" style="inset-inline-start:${left}%;width:${width}%"></div></div>
        <div class="wx-rainbar"><div class="rain" style="width:${Math.min(100,Math.max(p,rs*10))}%"></div></div>
        <div class="wx-temps"><span class="tmax">↑ ${tmax}°</span><span class="tmin">↓ ${tmin}°</span></div>
      </div>`;
    }
  }).catch(()=>elUpd.textContent='تعذر جلب الطقس');
})();
</script>


  <div class="wrap">
    <header>
      <h1>لوحة الأخبار من أعمـــــــال</h1>
      <div class="note">تحديث تلقائي كل <?= (int)($AUTO_REFRESH_SEC/60) ?> دقيقة </div>
    </header>

    <?php
      $ph='data:image/svg+xml;utf8,'.rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="1200" height="675"><rect width="100%" height="100%" fill="#0e141b"/></svg>');
      foreach ($pages as $pi=>$page):
    ?>
      <div class="page<?= $pi===0?' active':'' ?>">
        <div class="grid">
          <?php foreach ($page as $it): ?>
            <div class="card">
              <div class="thumb"><img loading="eager" src="<?= htmlspecialchars($it['img'] ?: $ph) ?>" alt=""></div>
              <div class="body">
                <div class="title"><?= htmlspecialchars($it['title'] ?: '') ?></div>
                <?php if(!empty($it['desc'])): ?><p class="desc"><?= htmlspecialchars($it['desc']) ?></p><?php endif; ?>
                <div class="meta">
                  <span class="badge"><?= htmlspecialchars($it['feedTitle']) ?></span>
                  <span><?= htmlspecialchars(time_ago($it['date'])) ?></span>
                </div>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endforeach; ?>

  </div>

<script>
  // simple page rotation (no interaction needed)
  const PAGES = Array.from(document.querySelectorAll('.page'));
  let i = 0;
  const rotateMs = <?= (int)$ROTATE_MS ?>;
  setInterval(() => {
    PAGES[i].classList.remove('active');
    i = (i + 1) % PAGES.length;
    PAGES[i].classList.add('active');
  }, Math.max(rotateMs, 3000));
</script>
</body>
</html>
