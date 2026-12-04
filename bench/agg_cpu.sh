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
    if($i ~ /GET/){r=$i}
  }
  n[r]++; cu[r]+=c; uu[r]+=u; su[r]+=s; wu[r]+=w
}
END{
  for(k in n)
    printf "%-18s n=%d  avg_cpu_us=%.0f  avg_user_us=%.0f  avg_sys_us=%.0f  avg_wall_us=%.0f\n",
      k, n[k], cu[k]/n[k], uu[k]/n[k], su[k]/n[k], wu[k]/n[k]
}' "$F" | sort
