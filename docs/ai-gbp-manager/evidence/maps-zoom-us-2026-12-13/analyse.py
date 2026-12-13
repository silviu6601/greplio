import json,statistics,math
r=json.load(open('raw.json'))
def items(x): return [i for i in ((x['result'] or [{}])[0].get('items') or []) if i.get('type')=='maps_search']
def km(a,b):
    la1,lo1,la2,lo2=map(math.radians,(*a,*b))
    h=math.sin((la2-la1)/2)**2+math.cos(la1)*math.cos(la2)*math.sin((lo2-lo1)/2)**2
    return 12742*math.asin(math.sqrt(h))
ids={}
for x in r:
    its=items(x)
    t=[i.get('rank_group') for i in its if (i.get('title') or '').lower().startswith('downtown dental')]
    d=[km(x['coords'],(i['latitude'],i['longitude'])) for i in its if i.get('latitude')]
    ids[(x['point'],x['zoom'],x['search_places'])]={i.get('cid') for i in its}
    print(x['point'],x['zoom'],int(x['search_places']),len(its),'target',t,'median/max km',(round(statistics.median(d),2),round(max(d),2)) if d else None,'first',[i['title'] for i in its[:3]] if x['point']=='centre' else '')
j=lambda a,b:len(a&b)/len(a|b) if a|b else 0
pts=['centre','nw','ne','sw','se']
for z in (10,14,17):
    v=[j(ids[(a,z,True)],ids[(b,z,True)]) for k,a in enumerate(pts) for b in pts[k+1:]]
    print(z,'mean overlap',round(sum(v)/len(v),2),'on/off',round(j(ids[('centre',z,True)],ids[('centre',z,False)]),2))
