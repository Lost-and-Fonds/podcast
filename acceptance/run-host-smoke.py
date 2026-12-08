#!/usr/bin/env python3
import functools
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
import json
from pathlib import Path
import subprocess
import sys
import threading

provider, core, umoci, layout, digest, root = sys.argv[1:]
root = Path(root).resolve()
root.mkdir()
media = root / "media"
media.mkdir()
host = Path(__file__).with_name("host-smoke.php")


def ffmpeg(*args):
    subprocess.run(["ffmpeg", "-hide_banner", "-loglevel", "error", *args], cwd=media, check=True)


def smoke(kind, source):
    stage = root / kind
    stage.mkdir()
    result = subprocess.check_output(
        ["php", host, core, umoci, layout, digest, stage, provider, source, kind],
        text=True, timeout=90,
    )
    print(result, end="")
    return json.loads(subprocess.check_output([
        "ffprobe", "-v", "error", "-show_streams", "-show_format", "-show_chapters",
        "-of", "json", json.loads(result)["path"],
    ], text=True))


ffmpeg("-f", "lavfi", "-i", "testsrc2=size=160x90:rate=12:duration=2",
       "-an", "-c:v", "libx264", "video.mp4")
ffmpeg("-f", "lavfi", "-i", "sine=frequency=1000:sample_rate=48000:duration=2",
       "-c:a", "aac", "audio.m4a")

if provider == "podcast":
    (media / "metadata").write_text(
        ";FFMETADATA1\ntitle=Acceptance Fixture\n[CHAPTER]\nTIMEBASE=1/1000\n"
        "START=0\nEND=1200\ntitle=Opening\n"
    )
    ffmpeg("-i", "video.mp4", "-i", "audio.m4a", "-i", "metadata",
           "-map_metadata", "2", "-map_chapters", "2", "-c", "copy", "input.mp4")
    output = smoke("audio", media / "input.mp4")
    stream, = output["streams"]
    assert stream["codec_name"] == "mp3", stream
    assert stream["sample_rate"] == "44100" and stream["channels"] == 2, stream
    assert stream["bit_rate"] == "128000", stream
    assert output["format"]["tags"]["title"] == "Acceptance Fixture", output
    assert output["chapters"][0]["tags"]["title"] == "Opening", output
elif provider == "youtube":
    for kind, source in (("video", "video.mp4"), ("audio", "audio.m4a")):
        ffmpeg("-i", source, "-c", "copy", "-hls_time", "1",
               "-hls_playlist_type", "vod", f"{kind}.m3u8")
    (media / "master.m3u8").write_text(
        '#EXTM3U\n#EXT-X-MEDIA:TYPE=AUDIO,GROUP-ID="audio",NAME="main",'
        'DEFAULT=YES,AUTOSELECT=YES,URI="audio.m3u8"\n'
        '#EXT-X-STREAM-INF:BANDWIDTH=300000,RESOLUTION=160x90,'
        'CODECS="avc1.64000a,mp4a.40.2",AUDIO="audio"\nvideo.m3u8\n'
    )
    handler = functools.partial(SimpleHTTPRequestHandler, directory=media)
    with ThreadingHTTPServer(("127.0.0.1", 0), handler) as server:
        thread = threading.Thread(target=server.serve_forever, daemon=True)
        thread.start()
        url = f"http://127.0.0.1:{server.server_port}"
        video = smoke("video", f"{url}/master.m3u8")
        assert sorted(stream["codec_name"] for stream in video["streams"]) == ["aac", "h264"], video
        audio = smoke("audio", f"{url}/audio.m4a")
        stream, = audio["streams"]
        assert stream["codec_name"] == "mp3" and stream["bit_rate"] == "128000", stream
        server.shutdown()
        thread.join()
else:
    raise ValueError(f"Unknown provider {provider}")
