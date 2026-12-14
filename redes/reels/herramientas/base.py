"""Corta, encuadra y une los planos de un reel (1080x1920, 30 fps, SDR).
Uso: python3 -I base.py segmentos.json carpeta_clips carpeta_salida
"""
import json, subprocess, sys, os
seg_json, clips, out = sys.argv[1:4]
d = json.load(open(seg_json)); fps = d["fps"]
os.makedirs(out, exist_ok=True)
TM = ("zscale=t=linear:npl=203,format=gbrpf32le,zscale=p=bt709,tonemap=hable:desat=0,"
      "zscale=t=bt709:m=bt709:r=tv,format=yuv420p,eq=saturation=0.94")
partes = []
for s in d["segmentos"]:
    dur = s["fin"] - s["ini"]
    crop = f"crop=w=iw/{s['z']}:h=ih/{s['z']}:x=iw*{s['cx']}-ow/2:y=ih*{s['cy']}-oh/2"
    vf = f"{TM},{crop},scale=1080:1920:flags=lanczos,fps={fps},setsar=1"
    af = f"aresample=48000,afade=t=in:d=0.02,afade=t=out:st={dur-0.03:.3f}:d=0.03"
    if s.get("congelar"):
        vf += f",tpad=stop_mode=clone:stop_duration={s['congelar']}"
        af += f",apad=pad_dur={s['congelar']}"
    p = os.path.join(out, f"{s['id']}.mp4"); partes.append(p)
    firma = json.dumps(s, sort_keys=True); fp = p.replace(".mp4", ".json")
    if os.path.exists(p.replace(".mp4", ".mov")) and os.path.exists(fp) and open(fp).read() == firma:
        print("igual", s["id"], flush=True); continue
    subprocess.run(["ffmpeg", "-v", "error", "-y", "-ss", f"{s['ini']}", "-t", f"{dur}",
                    "-i", os.path.join(clips, s["clip"] + ".MOV"), "-map", "0:v:0", "-map", "0:a:0",
                    "-vf", vf, "-af", af, "-c:v", "libx264", "-preset", "medium", "-crf", "14",
                    "-pix_fmt", "yuv420p", "-color_primaries", "bt709", "-color_trc", "bt709",
                    "-colorspace", "bt709", "-c:a", "pcm_s16le", p.replace(".mp4", ".mov")], check=True)
    open(fp, "w").write(firma)
    print("listo", s["id"], flush=True)
lst = os.path.join(out, "lista.txt")
open(lst, "w").write("".join(f"file '{p.replace('.mp4', '.mov')}'\n" for p in partes))
# Unir + limpiar voz: filtro de graves, reducción de ruido y normalización a -14 LUFS
subprocess.run(["ffmpeg", "-v", "error", "-y", "-f", "concat", "-safe", "0", "-i", lst,
                "-c:v", "copy", "-af", "highpass=f=80,afftdn=nr=12:nf=-40,loudnorm=I=-14:TP=-1.5:LRA=9",
                "-ar", "48000", "-c:a", "pcm_s16le", os.path.join(out, "base.mov")], check=True)
print("base lista")
