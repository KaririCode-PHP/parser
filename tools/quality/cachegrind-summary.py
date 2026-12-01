"""Summarize Xdebug cachegrind exclusive costs and calls; never treat them as wall time."""
import argparse
from collections import defaultdict
import gzip
import json
from pathlib import Path
import re

def summarize(path):
    names = {}
    costs = defaultdict(int)
    counts = defaultdict(int)
    current = None
    callee = None
    pending = False
    event = None
    event_name = None
    opener = gzip.open if path.suffix == '.gz' else open
    with opener(path, 'rt', encoding='utf-8', errors='replace') as stream:
        for raw in stream:
            line = raw.strip()
            if line.startswith('events:'):
                events = line.split()[1:]
                event = next((i for i, v in enumerate(events) if re.fullmatch(r'time(?:[_ (].*)?', v, re.IGNORECASE)), None)
                event_name = events[event] if event is not None else None
            elif line.startswith(('fn=', 'cfn=')):
                key, name = line.split('=', 1)
                match = re.fullmatch(r'\((\d+)\)(?: (.*))?', name)
                if match:
                    ident, value = match.groups()
                    if value:
                        names[ident] = value
                    name = names.get(ident, '(' + ident + ')')
                if key == 'fn':
                    current = name
                    pending = False
                else:
                    callee = name
            elif line.startswith('calls='):
                if callee:
                    counts[callee] += int(line.split('=', 1)[1].split()[0])
                pending = True
            elif line and re.match(r'^(?:\d+|[+*-])', line) and event is not None:
                fields = line.split()
                if len(fields) > event + 1:
                    if pending:
                        pending = False
                    elif current:
                        costs[current] += int(fields[event + 1])
    if event is None or not costs:
        raise ValueError('No Xdebug Time event or exclusive costs found')
    total = sum(costs.values())
    rows = [{'function': name, 'exclusive_cost': cost, 'share': cost / total,
             'calls': counts[name]} for name, cost in sorted(costs.items(), key=lambda x: -x[1])]
    return {'file': path.name, 'event': event_name, 'total_exclusive_cost': total, 'functions': rows}

if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('input', type=Path)
    args = parser.parse_args()
    result = summarize(args.input)
    rows = result['functions']
    result['functions'] = rows[:60]
    result['kariricode'] = [row for row in rows if 'KaririCode' in row['function']][:40]
    print(json.dumps(result, indent=2))
