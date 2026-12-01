"""Small independent Cachegrind fixture for exclusive-cost accounting."""
import importlib.util
from pathlib import Path
from tempfile import TemporaryDirectory

path = Path(__file__).with_name('cachegrind-summary.py')
spec = importlib.util.spec_from_file_location('summary', path)
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)
with TemporaryDirectory() as tmp:
    fixture = Path(tmp) / 'cachegrind.out.test'
    fixture.write_text('''version: 1
positions: line
events: Time_(10ns) Memory_(bytes)
fl=(1) test.php
fn=(1) outer
10 12 0
cfl=(1)
cfn=(2) inner
calls=2 20 0
11 30 0
12 3 0
fl=(1)
fn=(2)
20 30 0
''')
    report = module.summarize(fixture)
    rows = {row['function']: row for row in report['functions']}
    assert report['event'] == 'Time_(10ns)'
    assert report['total_exclusive_cost'] == 45
    assert rows['outer']['exclusive_cost'] == 15
    assert rows['inner']['exclusive_cost'] == 30
    assert rows['inner']['calls'] == 2
print('Cachegrind exclusive-cost fixture passed')
