#!/bin/bash
# f5.sh: web-installed-like shop (installer's install-shipping off file), hand-edited shipping.json, doctor, shipping-import without --force
W=/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r71/ops
SH=$W/upd/shop-f5; P=$W/upd/priv-f5; rm -rf $SH $P; mkdir -p $SH $P
cp -a $W/t63/. $SH/; rm -f $SH/config.php; chmod -R go-w $SH
php $W/scripts/mkconfig.php $SH $P sqlite x - 18651 >/dev/null
cd $SH; php cli/migrate.php --skip-backup | tail -1
php cli/setup.php install-shipping
cat $P/data/shipping-methods.json 2>/dev/null || find $P -name 'shipping*'
avail(){ php -r 'require "src/autoload.php"; Bootstrap::initStoreContext("/","","default"); foreach(["SK","DE"] as $c) echo "  $c: ", implode(",", array_map(fn($m)=>($m["code"]??$m["key"]??"?")."=".($m["price"]??"")."/".($m["delivery_days"]??""), Shipping::availableMethods($c, 1000))); echo "\n";'; }
echo "fresh:"; avail
php -r '$f="shipping.json"; $j=json_decode(file_get_contents($f),true); $j["methods"]["standard"]["rates"]=array_map(fn($r)=>is_array($r)?["base"=>555]+$r:$r,$j["methods"]["standard"]["rates"]); $j["methods"]["express"]["delivery_days"]="1 month"; file_put_contents($f,json_encode($j,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));'
echo "edited:"; avail
php cli/setup.php doctor --json | php -r '$d=json_decode(stream_get_contents(STDIN),true); foreach($d["checks"] as $c) if(stripos($c["name"],"ship")!==false) echo "  ",$c["status"]," ",$c["name"],": ",substr($c["message"],0,300)," -> ",substr($c["action"],0,200),"\n";'
cp shipping.json ../shipping.json.f5edited; cp $W/rel/r63/shipping.json shipping.json
php cli/setup.php shipping-import --from=../shipping.json.f5edited; echo "exit $?"
echo "after import:"; avail
php -r 'require "src/autoload.php"; Bootstrap::initStoreContext("/","","default"); foreach(["standard","express"] as $k) echo "  $k: ", json_encode(Shipping::methodConfig($k)), "\n";' | cut -c1-300
