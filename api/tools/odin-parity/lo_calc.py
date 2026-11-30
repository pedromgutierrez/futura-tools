# Recalcula a planilha Odin no LibreOffice com cenarios e extrai resultados.
import uno, sys, json, time, subprocess, os
from com.sun.star.beans import PropertyValue
def pv(n,v):
    p=PropertyValue(); p.Name=n; p.Value=v; return p
def connect():
    local=uno.getComponentContext()
    res=local.ServiceManager.createInstanceWithContext("com.sun.star.bridge.UnoUrlResolver",local)
    for i in range(60):
        try: return res.resolve("uno:socket,host=localhost,port=2002;urp;StarOffice.ComponentContext")
        except Exception: time.sleep(1)
    raise SystemExit("no LO")
if __name__=='__main__':
    path=os.path.abspath(sys.argv[1]); scen=json.load(open(sys.argv[2])); out=sys.argv[3]
    proc=subprocess.Popen(["soffice","--headless","--norestore","--accept=socket,host=localhost,port=2002;urp;"],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    ctx=connect(); smgr=ctx.ServiceManager
    desktop=smgr.createInstanceWithContext("com.sun.star.frame.Desktop",ctx)
    results=[]
    for s in scen:
        doc=desktop.loadComponentFromURL(uno.systemPathToFileUrl(path),"_blank",0,(pv("Hidden",True),pv("MacroExecutionMode",0)))
        sh=doc.Sheets
        for sheet,cell,val in s["set"]:
            c=sh.getByName(sheet).getCellRangeByName(cell)
            if isinstance(val,str) and val.startswith('='): c.setFormula(val)
            elif isinstance(val,str): c.setString(val)
            else: c.setValue(val)
        doc.calculateAll()
        o={"name":s["name"],"ranges":{}}
        for sheet,rng in s.get("dump",[]):
            o["ranges"][f"{sheet}!{rng}"]=[list(r) for r in sh.getByName(sheet).getCellRangeByName(rng).getDataArray()]
        results.append(o); doc.close(True)
    json.dump(results,open(out,'w'),indent=1,ensure_ascii=False)
    try: desktop.terminate()
    except Exception: pass
    proc.terminate()
