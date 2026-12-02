"""Historical extraction and unresolved-review guards; source is read-only."""
import hashlib,importlib.util,json,sys,unittest
from pathlib import Path
import openpyxl
from openpyxl.styles import PatternFill

ROOT=Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location('rota_history',ROOT/'deploy/build-rota-history-import.py')
history=importlib.util.module_from_spec(spec);spec.loader.exec_module(history)

class HistoryParserTests(unittest.TestCase):
    def setUp(self):self.sheet=openpyxl.Workbook().active
    def cell(self,value,colour='FFFFFF00'):
        cell=self.sheet.cell(1,1,value);cell.fill=PatternFill('solid',fgColor=colour);return cell
    def test_preserve_unknown_time_and_uncoloured_vacancy(self):
        self.assertIsNone(history.parse(self.cell('XXX','00000000'),221)[0])
        self.assertIsNone(history.parse(self.cell('17:30'),221)[0])
        self.assertIsNone(history.parse(self.cell('L/A'),4)[0])
        self.assertIsNone(history.parse(self.cell('N24'),3)[0])
    def test_timed_work_and_flags(self):
        shift,timed=history.parse(self.cell('05:30 17:30 /E'),4394)
        self.assertTrue(timed);self.assertEqual(shift['type_code'],'D');self.assertTrue(shift['extra_duty'])
        self.assertEqual(history.parse(self.cell('05:30 17:30'),4)[0]['type_code'],'D')
        self.assertIsNone(history.parse(self.cell('05:30 17:30'),221)[0])
        self.assertTrue(history.parse(self.cell('D/SC'),3)[0]['pattern_changed'])
        self.assertEqual(history.parse(self.cell('H /MRI'),3)[0]['display_code'],'H/MRI')
        self.assertEqual(history.parse(self.cell('A/?'),4)[0]['type_code'],'NAW')
        self.assertTrue(history.parse(self.cell('A/?'),4)[0]['pending_confirmation'])
    def test_actual_source_and_review_guards(self):
        if len(sys.argv)<2 or not sys.argv[1].lower().endswith('.xlsx'):self.skipTest('No source workbook passed.')
        source=Path(sys.argv[1]);before=hashlib.sha256(source.read_bytes()).hexdigest()
        draft=history.extract(source)
        self.assertEqual(len(draft['cells']),2729);self.assertEqual(len(draft['day_notes']),37)
        self.assertEqual(len({(c['staff_id'],c['shift_date']) for c in draft['cells']}),2729)
        self.assertTrue(all('2025-01-01'<=c['shift_date']<='2026-04-30' for c in draft['cells']))
        cells={(c['staff_id'],c['shift_date']):c for c in draft['cells']}
        self.assertEqual(cells[221,'2026-02-03']['content'],'nat')
        self.assertEqual(cells[4394,'2025-04-14']['type_code'],'D')
        self.assertTrue(cells[4394,'2025-04-14']['extra_duty'])
        self.assertIn('05:30 17:30',cells[4394,'2025-04-14']['note'])
        folder=ROOT/'runtime/rota-history-2025-2026-20261106'
        snapshot=json.loads((folder/'live-before.json').read_text(encoding='utf-8-sig'))
        review=json.loads((folder/'review-draft.json').read_text(encoding='utf-8-sig'))
        review['choices']['james_identities']=None
        result=history.finalise(draft,snapshot,review)
        self.assertEqual(result['review_status'],'draft');self.assertTrue(result['unresolved_questions'])
        self.assertEqual({p['staff_id'] for p in result['temporary_periods']},{4394,4398})
        review['choices']['april_training_notes']='leroy'
        merged=history.finalise(draft,snapshot,review)
        merged_cells={(c['staff_id'],c['shift_date']):c for c in merged['cells']}
        self.assertNotIn(('stewart_training','2025-04-13'),merged_cells)
        self.assertTrue(any('VISIT 18;30' in c.get('note',c.get('content','')) for c in merged['cells'] if c['staff_id']==3 and c['shift_date']=='2025-04-13'))
        self.assertEqual(hashlib.sha256(source.read_bytes()).hexdigest(),before)

    def test_reviewed_historical_attribution(self):
        if len(sys.argv)<2 or not sys.argv[1].lower().endswith('.xlsx'):self.skipTest('No source workbook passed.')
        folder=ROOT/'runtime/rota-history-2025-2026-20261106'
        review=json.loads((folder/'review-draft.json').read_text(encoding='utf-8-sig'))
        snapshot=json.loads((folder/'live-before.json').read_text(encoding='utf-8-sig'))
        result=history.finalise(history.extract(Path(sys.argv[1])),snapshot,review)
        self.assertEqual(result['review_status'],'approved');self.assertFalse(result['unresolved_questions'])
        self.assertEqual(result['new_staff'],{});self.assertEqual(result['overrides'],[])
        cells={(c['staff_id'],c['shift_date']):c for c in result['cells']}
        self.assertEqual(cells[213,'2025-04-26']['type_code'],'D')
        self.assertEqual(cells[213,'2025-04-29']['type_code'],'N')
        self.assertTrue(all(c['staff_id']!='stewart_training' for c in result['cells']))
        self.assertIn('Jon',cells[207,'2025-11-16']['content'])
        self.assertEqual(cells[207,'2025-11-19']['kind'],'text')
        for day in (11,12,13):self.assertEqual(cells[245,f'2025-11-{day:02}']['kind'],'text')
        self.assertEqual(cells[245,'2025-11-18']['type_code'],'XX')
        for day in (11,12,17,18,19,20):
            cell=cells[221,f'2026-04-{day:02}']
            self.assertIn(cell['type_code'],('XX','XXN'));self.assertEqual(cell['display_code'],'XX')
        for id,day,name,user in [(213,'2025-04-25','Vacant',None),(213,'2025-04-26','Stewart',11),(245,'2025-11-19','Stuart A',None),(207,'2025-11-17','Vacant',None),(213,'2025-02-01','James R',None),(232,'2025-10-01','James R',None)]:
            occupant=next(p for h in result['histories'] if h['staff_id']==id for p in h['segments'] if p['starts_on']<=day<=p['ends_on'])
            self.assertEqual((occupant['display_name'],occupant['user_id']),(name,user))

if __name__=='__main__':unittest.main(argv=[sys.argv[0]])
