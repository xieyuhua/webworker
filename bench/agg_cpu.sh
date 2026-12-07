#!/usr/bin/env bash
# 用法: agg_cpu.sh <path/to/<name>.cpu.log>  —— 按路由聚合每请求 CPU 用时
F="$1"
echo "=== 样本(前 4 行) ==="
head -4 "$F"
echo "=== 按路由聚合 ==="
awk -F'\t' '
{
  for(i=1;i<=NF;i++){
    if($i ~ /^cpu_us=/){split($i,a,"=");c=a[2]}
    if($i ~ /^user_us=/){split($i,b,"=");u=b[2]}
    if($i ~ /^sys_us=/){split($i,d,"=");s=d[2]}
    if($i ~ /^wall_us=/){split($i,e,"=");w=e[2]}
    if($i ~ /^queries=/){split($i,q,"=");qn=q[2]}
    if($i ~ /^db_us=/){split($i,z,"=");db=z[2]}
    if($i ~ /GET|POST|PUT|DELETE|PATCH/){r=$i}
  }
  cnt[r]++; cu[r]+=c; uu[r]+=u; su[r]+=s; wu[r]+=w; qq[r]+=qn; dd[r]+=db
}
END{
  for(k in cnt)
    printf "%-24s n=%d  cpu_us=%.0f  user_us=%.0f  sys_us=%.0f  wall_us=%.0f  queries=%.1f  db_us=%.0f\n",
      k, cnt[k], cu[k]/cnt[k], uu[k]/cnt[k], su[k]/cnt[k], wu[k]/cnt[k], qq[k]/cnt[k], dd[k]/cnt[k]
}' "$F" | sort
