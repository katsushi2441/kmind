#!/usr/bin/env python3
"""u2net（~/.u2net/u2net.onnx）で、白地の素材から物の形のマスクを作る（make_mind_mascot.py の切り抜き用）。
onnxruntime のある環境で動かす: /home/kojima/work/LivePortrait/.venv-liveportrait/bin/python kmind/scripts/u2net_mask.py in.png out_mask.png
"""
import sys
import numpy as np
import onnxruntime as ort
from PIL import Image
from pathlib import Path

src, dst = sys.argv[1], sys.argv[2]
im = Image.open(src).convert("RGB")
x = np.asarray(im.resize((320, 320), Image.LANCZOS), dtype=np.float32) / 255.0
x = (x - [0.485, 0.456, 0.406]) / [0.229, 0.224, 0.225]
x = x.transpose(2, 0, 1)[None].astype(np.float32)
s = ort.InferenceSession(str(Path.home() / ".u2net" / "u2net.onnx"), providers=["CPUExecutionProvider"])
y = s.run(None, {s.get_inputs()[0].name: x})[0][0, 0]
y = (y - y.min()) / (y.max() - y.min() + 1e-8)
Image.fromarray((y * 255).astype(np.uint8)).resize(im.size, Image.LANCZOS).save(dst)
print(dst)
