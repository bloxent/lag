"""A pretended Minecraft server: the console commands and files as Paper 26.4.1, Paper 1.21.11 and the plain server 26.4.1 showed them.

It is not the game and holds nothing of it. The file /mode says how it does: fine, slow, sometimes, silent, frozen, plain (only what the plain server
knows), none (no numbers at all), busy (somebody else uses the profiler). A line in /print.txt is printed as the log would. /told.txt holds every line it was told.
"""
import os
import select
import shutil
import sys
import time


def out(text, kind='INFO'):
    for line in text.split('\n'):
        print(time.strftime('[%H:%M:%S ') + kind + ']: ' + line, flush=True)


def read(path, other=''):
    try:
        with open(path, encoding='utf-8') as file:
            return file.read()
    except OSError:
        return other


B = '[⚡] '
UNKNOWN = 'Unknown or incomplete command. See below for error\n%s<--[HERE]'
NUMBERS = {'fine': ('20.0', '*20.0', '20.0', '0.4/6.5/9.1/22.4', '6.8'), 'slow': ('11.2', '11.4', '14.0', '40.1/85.2/120.4/410.0', '88.0'), 'sometimes': ('19.8', '19.4', '19.9', '5.0/22.0/71.0/240.0', '27.0')}
last = 0
running = True


def answer(line):
    global last, running
    mode = read('mode', 'fine').strip() or 'fine'
    if mode == 'silent':
        return
    n = NUMBERS.get(mode, NUMBERS['fine'])
    if line == 'stop':
        out('Stopping the server\nSaving players')
        running = False
    elif line == 'list':
        out('There are %s of a max of 20 players online: ' % (read('people', '3').strip()))
    elif line == 'tick query' and mode != 'none':
        out('System chat: ' + ('The game is frozen' if mode == 'frozen' else 'The game is running normally') + '\nSystem chat: Target tick rate: 20.0 per second.\nSystem chat: Average time per tick: %sms (Target: 50.0ms)\nSystem chat: Percentiles: P50: 6.1ms P95: 9.2ms P99: 30.8ms. Sample: 100' % n[4])
    elif mode in ('none', 'plain', 'frozen'):
        out(UNKNOWN % line)
    elif line == 'tps':
        out('TPS from last 1m, 5m, 15m: %s, %s, %s' % n[:3])
    elif line == 'mspt':
        out('Server tick times (avg/min/max) from last 5s, 10s, 1m:\n◴ 6.8/0.5/16.4, 6.9/0.5/20.4, %s/0.4/22.4' % n[4])
    elif line == 'spark':
        out(B + 'spark v%s' % read('spark', '1.10.191').strip())
    elif line == 'spark tps':
        people = read('people', '3').strip()
        # As on a busy server: the answer to the next question stands in the middle of this one.
        out(B + 'TPS from last 5s, 10s, 1m, 5m, 15m:\nThere are ' + people + ' of a max of 20 players online: \n%s %s, %s, %s, %s, %s\n%s\n%sTick durations (min/med/95%%ile/max ms) from last 10s, 1m:\n%s %s;  %s\n%s\n%sCPU usage from last 10s, 1m, 15m:\n%s 3%%, 10%%, 10%%  (system)\n%s 2%%, 8%%, 8%%  (process)' % (B, n[0], n[0], *n[:3], B, B, B, n[3], n[3], B, B, B, B))
    elif line == 'spark profiler info':
        if mode == 'busy':
            out(B + 'Profiler is already running!\n' + B + 'So far, it has profiled for 12s.')
        else:
            out(B + 'Profiler is already running!\n' + B + 'It was started automatically when spark enabled and has been running in the background for 4m 3s.')
    elif line == 'spark profiler stop --save-to-file':
        os.makedirs('plugins/spark', exist_ok=True)
        name = 'plugins/spark/profile-%s.sparkprofile' % time.strftime('%Y-%m-%d_%H.%M.%S')
        shutil.copy('sample.bin', name)
        out(B + 'Stopping the profiler & saving results, please wait...\n' + B + 'Data has been written to: ' + name)
    else:
        out(UNKNOWN % line)


with open('pid.txt', 'w') as file:
    file.write(' '.join(sys.argv[1:]))
out('Done (1.234s)! For help, type "help"')
while running:
    if select.select([sys.stdin], [], [], 0.2)[0]:
        line = sys.stdin.readline()
        if not line:
            break
        line = line.strip()
        if line:
            with open('told.txt', 'a', encoding='utf-8') as file:
                file.write(line + '\n')
            answer(line)
    if os.path.exists('link.txt'):
        # A file that is a link, as a program on the server could make one.
        name = read('link.txt').strip()
        os.remove('link.txt')
        os.replace(name, name + '.true')
        os.symlink(name + '.true', name)
    if os.path.exists('print.txt'):
        text = read('print.txt').strip('\n')
        os.remove('print.txt')
        if text:
            out(text)
